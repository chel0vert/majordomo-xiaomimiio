#!/usr/bin/env python3
"""Помощник модуля xiaomimiio для пылесоса Dreame (dreame.vacuum.mc1808).

Команды:
  rooms     читает с stdin JSON {"region","user_id","ssecurity","service_token","ip"} и печатает JSON со списком
            помещений основной карты (id, площадь, границы в мм, соседи). Только чтение, пылесосу ничего не шлёт.
  qr-login  вход в облако Xiaomi по QR-коду из приложения Mi Home; печатает JSON {"user_id","ssecurity","service_token"}.
            Подходит, когда вход по паролю требует капчу. Блокируется до подтверждения входа (до 2 минут).
  qr-start  первый шаг входа для веб-интерфейса: читает с stdin {"state_file"}, создаёт QR-код, запускает фоновый процесс,
            который держит одно непрерывное соединение ожидания подтверждения, и печатает {"qr_image" (data URI)}.
  qr-poll   второй шаг: читает с stdin {"state_file"} и мгновенно печатает статус входа: {"pending": true}, {"done": true,
            "user_id", "ssecurity", "service_token"} или ошибку. Файл состояния удаляется после завершения входа.
  qr-wait   служебная команда: фоновое ожидание подтверждения (её запускает qr-start).

Зависимость: requests. Протокол запросов к облаку (подпись и RC4) описан по проектам micloud и
Xiaomi-Cloud-Map-Extractor, формат карты - по dreame/map_data_parser.py последнего.
"""
import base64
import hashlib
import json
import os
import platform
import random
import re
import shutil
import socket
import ssl
import string
import subprocess
import sys
import time
import traceback
import zlib
from urllib.parse import urlparse

import requests

# Версия помощника: модуль проверяет её (xiaomimiio::DREAME_HELPER_VERSION) и сообщает, если на сервер скопирован старый файл
HELPER_VERSION = 9
MODEL = "dreame.vacuum.mc1808"
MAP_NAME = "0"  # основная карта; остальные имена - карты прошлых уборок
HEADER_SIZE = 27
FRAME_TYPE_I = 73
TIMEOUT = 30


def rc4(key: bytes, data: bytes) -> bytes:
    s = list(range(256))
    j = 0
    for i in range(256):
        j = (j + s[i] + key[i % len(key)]) % 256
        s[i], s[j] = s[j], s[i]
    i = j = 0
    out = bytearray()
    for n in range(1024 + len(data)):  # первые 1024 байта гаммы отбрасываются
        i = (i + 1) % 256
        j = (j + s[i]) % 256
        s[i], s[j] = s[j], s[i]
        if n >= 1024:
            out.append(data[n - 1024] ^ s[(s[i] + s[j]) % 256])
    return bytes(out)


def signed_nonce(ssecurity: str, nonce: str) -> str:
    digest = hashlib.sha256(base64.b64decode(ssecurity) + base64.b64decode(nonce)).digest()
    return base64.b64encode(digest).decode()


def enc_signature(url: str, method: str, snonce: str, params: dict) -> str:
    path = urlparse(url).path.replace("/app/", "/", 1)
    parts = [method.upper(), path] + [f"{k}={v}" for k, v in params.items()] + [snonce]
    return base64.b64encode(hashlib.sha1("&".join(parts).encode()).digest()).decode()


# ---------- Журнал ----------
# Пишется в общий файл вместе с PHP-частью модуля (путь передаёт модуль). Секреты (ssecurity, serviceToken,
# значения cookie, параметры ссылок с билетом входа) в журнал не попадают.
LOG_NAME = "xiaomimiio_dreame_qr.log"
LOG = {"file": None, "tag": "helper"}


def setup_log(path, tag: str):
    LOG["tag"] = tag
    if isinstance(path, str) and os.path.isabs(path) and os.path.basename(path) == LOG_NAME and not os.path.islink(path):
        LOG["file"] = path


def scrub(text) -> str:
    """Убирает из текста параметры ссылок (в них билет входа)."""
    return re.sub(r"\?[^\s'\"<>]*", "?...", str(text))


def log(message: str):
    path = LOG["file"]
    if not path:
        return
    try:
        if os.path.exists(path) and os.path.getsize(path) > 200000:
            with open(path, "rb") as f:
                f.seek(-100000, os.SEEK_END)
                tail = f.read()
            with open(path, "wb") as f:
                f.write(tail[tail.find(b"\n") + 1:])
        with open(path, "a", encoding="utf-8") as f:
            f.write("%s %s[%d] %s\n" % (time.strftime("%Y-%m-%d %H:%M:%S"), LOG["tag"], os.getpid(), message))
    except OSError:
        pass


def log_exception(where: str):
    log("ИСКЛЮЧЕНИЕ в %s:" % where)
    for line in scrub(traceback.format_exc()).rstrip().splitlines():
        log("    " + line)


def mask(value, keep: int = 3) -> str:
    text = str(value or "")
    return ("%s...(%d симв.)" % (text[:keep], len(text))) if text else "(пусто)"


def safe_url(url) -> str:
    parts = urlparse(str(url or ""))
    return "%s://%s%s%s" % (parts.scheme, parts.netloc, parts.path, "?..." if parts.query else "")


def safe_headers(headers) -> dict:
    out = {}
    for key, value in headers.items():
        if key.lower() in ("set-cookie", "cookie", "authorization", "proxy-authorization"):
            out[key] = "<скрыто, %d симв.>" % len(value)
        else:
            out[key] = value[:120]
    return out


def describe_response(resp, elapsed=None, body: bool = True) -> str:
    """Подробное описание HTTP-ответа для журнала (без секретов)."""
    parts = ["HTTP %d %s" % (resp.status_code, resp.reason or ""), "url=" + safe_url(resp.url)]
    if elapsed is not None:
        parts.append("за %.1f с" % elapsed)
    if resp.history:
        parts.append("редиректы: " + " -> ".join("%d %s" % (h.status_code, safe_url(h.headers.get("Location", ""))) for h in resp.history))
    parts.append("заголовки ответа: " + json.dumps(safe_headers(resp.headers), ensure_ascii=False))
    request_headers = safe_headers(resp.request.headers) if resp.request is not None else {}
    cookie_header = resp.request.headers.get("Cookie", "") if resp.request is not None else ""
    if cookie_header:
        request_headers["Cookie"] = "имена: " + ",".join(c.split("=")[0].strip() for c in cookie_header.split(";"))
    parts.append("заголовки запроса: " + json.dumps(request_headers, ensure_ascii=False))
    if body:
        text = resp.text or ""
        if resp.status_code != 200:
            parts.append("тело (%d симв.): %r" % (len(text), " ".join(text.split())[:300]))
        else:
            parts.append("тело: %d симв., %s" % (len(text), summarize_json(text)))
    return "; ".join(parts)


def summarize_json(text: str) -> str:
    """Ключи JSON-ответа и несекретные поля (код, описание), значения остальных полей не выводятся."""
    try:
        data = json.loads(text.replace("&&&START&&&", ""))
    except ValueError:
        return "не JSON: %r" % " ".join(text.split())[:120]
    if not isinstance(data, dict):
        return "JSON: " + type(data).__name__
    plain = {k: data[k] for k in ("code", "result", "desc", "description", "timeout", "timeInterval") if k in data}
    return "ключи=%s, поля=%s" % (sorted(data.keys()), json.dumps(plain, ensure_ascii=False))


def log_environment():
    """Сведения об окружении процесса: версии, пути, прокси, DNS."""
    try:
        import urllib3
        urllib3_version = urllib3.__version__
    except Exception:
        urllib3_version = "?"
    log("помощник v%d, python %s [%s], %s, requests %s, urllib3 %s, %s" % (
        HELPER_VERSION, sys.version.split()[0], sys.executable or "sys.executable пуст", platform.platform(),
        requests.__version__, urllib3_version, ssl.OPENSSL_VERSION))
    log("процесс: uid=%s cwd=%s файл=%s" % (os.getuid() if hasattr(os, "getuid") else "?", os.getcwd(), os.path.abspath(__file__)))
    env_present = [k for k in ("PATH", "HOME", "LANG", "TMPDIR", "SSL_CERT_FILE", "REQUESTS_CA_BUNDLE") if os.environ.get(k)]
    log("переменные окружения: " + (", ".join(env_present) if env_present else "нет ни PATH, ни HOME (окружение очищено)"))
    for key in ("HTTP_PROXY", "HTTPS_PROXY", "ALL_PROXY", "NO_PROXY", "http_proxy", "https_proxy", "all_proxy", "no_proxy"):
        if os.environ.get(key):
            parts = urlparse(os.environ[key])
            log("прокси %s=%s" % (key, "%s://%s" % (parts.scheme, parts.hostname or os.environ[key][:60]) + (":%s" % parts.port if parts.port else "")))
    log_dns("account.xiaomi.com")


def log_dns(host: str):
    started = time.time()
    try:
        addresses = sorted({info[4][0] for info in socket.getaddrinfo(host, 443, proto=socket.IPPROTO_TCP)})
        log("DNS %s -> %s (%.2f с)" % (host, ", ".join(addresses), time.time() - started))
    except OSError as e:
        log("DNS %s: ОШИБКА %s" % (host, e))


def log_clock_skew(resp):
    """Расхождение часов сервера и локальных часов по заголовку Date ответа."""
    date = resp.headers.get("Date")
    if not date:
        return
    try:
        from email.utils import parsedate_to_datetime
        skew = time.time() - parsedate_to_datetime(date).timestamp()
        log("часы: сервер Xiaomi %s, расхождение с локальными %+.0f с%s" % (date, skew, " (ВНИМАНИЕ: часы сервера MajorDoMo сильно расходятся)" if abs(skew) > 120 else ""))
    except (TypeError, ValueError):
        pass



class CloudError(Exception):
    pass


class XiaomiCloud:
    def __init__(self, region: str, user_id: str, ssecurity: str, service_token: str):
        self.region = (region or "ru").strip().lower()
        self.user_id = str(user_id)
        try:
            base64.b64decode(ssecurity, validate=True)
        except Exception:
            raise CloudError("ssecurity задан неверно: ожидается строка base64, как её выдаёт qr-login")
        self.ssecurity = ssecurity
        self.session = requests.Session()
        agent = "".join(random.choice("ABCDE") for _ in range(13))
        self.session.headers.update({
            "User-Agent": f"Android-7.1.1-1.0.0-ONEPLUS A3010-136-{agent} APP/xiaomi.smarthome APPV/62830",
            "Accept-Encoding": "identity",
            "x-xiaomi-protocal-flag-cli": "PROTOCAL-HTTP2",
            "content-type": "application/x-www-form-urlencoded",
            "MIOT-ENCRYPT-ALGORITHM": "ENCRYPT-RC4",
        })
        self.session.cookies.update({
            "sdkVersion": "3.8.6",
            "deviceId": "".join(random.choice(string.ascii_lowercase) for _ in range(6)),
            "userId": self.user_id,
            "yetAnotherServiceToken": service_token,
            "serviceToken": service_token,
            "locale": "en_GB",
            "timezone": "GMT+02:00",
            "is_daylight": "1",
            "dst_offset": "3600000",
            "channel": "MI_APP_STORE",
        })

    def api_url(self, path: str) -> str:
        host = ("" if self.region == "cn" else self.region + ".") + "api.io.mi.com"
        return f"https://{host}/app{path}"

    def request(self, path: str, data: dict) -> dict:
        url = self.api_url(path)
        millis = int(time.time() * 1000)
        nonce = base64.b64encode(os.urandom(8) + (millis // 60000).to_bytes(4, "big")).decode()
        snonce = signed_nonce(self.ssecurity, nonce)
        key = base64.b64decode(snonce)

        params = {"data": json.dumps(data)}
        params["rc4_hash__"] = enc_signature(url, "POST", snonce, params)
        params = {k: base64.b64encode(rc4(key, v.encode())).decode() for k, v in params.items()}
        params["signature"] = enc_signature(url, "POST", snonce, params)
        params["ssecurity"] = self.ssecurity
        params["_nonce"] = nonce

        started = time.time()
        resp = self.session.post(url, data=params, timeout=TIMEOUT)
        log("облако Xiaomi: POST %s -> HTTP %d за %.1f с, ответ %d байт" % (path, resp.status_code, time.time() - started, len(resp.content)))
        if resp.status_code in (401, 403):
            raise CloudError("Облако отклонило сессию (HTTP %d): токен устарел, получите новый" % resp.status_code)
        resp.raise_for_status()
        try:
            return json.loads(rc4(key, base64.b64decode(resp.text)))
        except Exception:
            log("не удалось расшифровать ответ облака (регион %s, начало ответа: %r)" % (self.region, resp.text[:60]))
            raise CloudError("Не удалось расшифровать ответ облака: неверный ssecurity или регион?")

    def find_device(self, ip: str) -> dict:
        resp = self.request("/home/device_list", {"getVirtualModel": False, "getHuamiDevices": 0})
        devices = [d for d in (resp.get("result") or {}).get("list", []) if d.get("model") == MODEL]
        if not devices:
            raise CloudError(f"В аккаунте (регион {self.region}) нет устройств {MODEL}")
        for dev in devices:
            if ip and dev.get("localip") == ip:
                return dev
        if len(devices) == 1:
            return devices[0]
        raise CloudError(f"В аккаунте несколько {MODEL}, ни у одного localip не равен {ip}")

    def download_map(self, uid: str, did: str, map_name: str) -> bytes:
        resp = self.request("/v2/home/get_interim_file_url", {"obj_name": f"{uid}/{did}/{map_name}"})
        url = (resp.get("result") or {}).get("url")
        if not url:
            raise CloudError(f"Облако не вернуло ссылку на карту {map_name}: {resp.get('message') or resp}")
        file_resp = requests.get(url, timeout=TIMEOUT)
        file_resp.raise_for_status()
        return decode_map(file_resp.content)


def decode_map(raw: bytes) -> bytes:
    text = raw.decode().strip().replace("_", "/").replace("-", "+")
    return zlib.decompress(base64.decodebytes(text.encode()))


def int16(data: bytes, offset: int) -> int:
    return int.from_bytes(data[offset:offset + 2], "little", signed=True)


def split_map(raw: bytes):
    """(заголовок, пиксели, JSON-хвост) полного I-кадра карты."""
    if len(raw) < HEADER_SIZE:
        raise CloudError("Слишком короткий файл карты")
    pixel_size = int16(raw, 17)
    header = {
        "frame_type": raw[4],
        "pixel_size": pixel_size,
        "width": int16(raw, 19),
        "height": int16(raw, 21),
        "left": round(int16(raw, 23) / pixel_size) if pixel_size else 0,
        "top": round(int16(raw, 25) / pixel_size) if pixel_size else 0,
    }
    if header["frame_type"] != FRAME_TYPE_I:
        raise CloudError("Файл не содержит полную карту (frame_type=%d)" % header["frame_type"])
    size = header["width"] * header["height"]
    if len(raw) < HEADER_SIZE + size:
        raise CloudError("Файл карты короче сетки пикселей из заголовка")
    tail = raw[HEADER_SIZE + size:]
    return header, raw[HEADER_SIZE:HEADER_SIZE + size], (json.loads(tail.decode()) if tail else {})


def room_stats(pixels: bytes, width: int, id_of) -> dict:
    rooms = {}
    for idx, px in enumerate(pixels):
        room_id = id_of(px)
        if not room_id:
            continue
        x, y = idx % width, idx // width
        r = rooms.get(room_id)
        if r is None:
            rooms[room_id] = {"x0": x, "y0": y, "x1": x, "y1": y, "count": 1}
        else:
            r["x0"], r["y0"] = min(r["x0"], x), min(r["y0"], y)
            r["x1"], r["y1"] = max(r["x1"], x), max(r["y1"], y)
            r["count"] += 1
    return rooms


def seg_info(meta: dict) -> dict:
    info = {}
    for key, value in (meta.get("seg_inf") or {}).items():
        value = value or {}
        raw_name = value.get("name", "")
        try:
            name = base64.b64decode(raw_name).decode("utf-8") if raw_name else ""
        except Exception:
            name = raw_name
        info[int(key)] = {"name": name, "neighbors": value.get("nei_id", [])}
    return info


def collect_rooms(raw: bytes) -> list:
    header, pixels, meta = split_map(raw)
    found = {}  # id -> {"header", "stats"}

    # Комнаты из пикселей основной карты: id = px >> 2
    for rid, st in room_stats(pixels, header["width"], lambda px: (px >> 2) if 0 < (px >> 2) < 62 else 0).items():
        found[rid] = {"header": header, "stats": st}
    names = seg_info(meta)

    # Вложенная карта комнат (rism): id = px & 0x7F, бит 7 - стена; у этой модели комнаты лежат здесь
    if meta.get("rism") and meta.get("ris") == 2:
        r_header, r_pixels, r_meta = split_map(decode_map(meta["rism"].encode()))
        for rid, st in room_stats(r_pixels, r_header["width"], lambda px: 0 if px >> 7 else px & 0x7F).items():
            found[rid] = {"header": r_header, "stats": st}
        for rid, info in seg_info(r_meta).items():
            names.setdefault(rid, info)
            if info["name"]:
                names[rid] = info
    for rid in names:
        found.setdefault(rid, None)

    rooms = []
    for rid in sorted(found):
        room = {"id": rid, "name": (names.get(rid) or {}).get("name", ""),
                "neighbors": (names.get(rid) or {}).get("neighbors", []), "area": None, "zone": ""}
        if found[rid]:
            h, st = found[rid]["header"], found[rid]["stats"]
            k = h["pixel_size"]
            room["area"] = round(st["count"] * (k / 1000) ** 2, 1)
            room["zone"] = "%d,%d,%d,%d" % ((st["x0"] + h["left"]) * k, (st["y0"] + h["top"]) * k,
                                           (st["x1"] + h["left"]) * k, (st["y1"] + h["top"]) * k)
        rooms.append(room)
    return rooms


def cmd_rooms() -> dict:
    cfg = json.load(sys.stdin)
    setup_log(cfg.get("log_file"), "rooms")
    log("получение комнат: регион=%s, userId=%s, ssecurity=%s, serviceToken=%s, ip устройства=%s" % (
        cfg.get("region") or "ru", mask(cfg.get("user_id")), "задан" if cfg.get("ssecurity") else "ПУСТО",
        "задан" if cfg.get("service_token") else "ПУСТО", cfg.get("ip") or "(нет)"))
    for key in ("user_id", "ssecurity", "service_token"):
        if not cfg.get(key):
            raise CloudError(f"Не задано поле {key}")
    cloud = XiaomiCloud(cfg.get("region"), cfg["user_id"], cfg["ssecurity"], cfg["service_token"])
    device = cloud.find_device(cfg.get("ip", ""))
    did = str(device["did"])
    log("устройство в облаке: имя=%r, did=%s, localip=%s" % (device.get("name"), mask(did), device.get("localip")))
    raw = cloud.download_map(device.get("uid") or cloud.user_id, did, MAP_NAME)
    rooms = collect_rooms(raw)
    log("карта: %d байт, комнат %d: %s" % (len(raw), len(rooms), [(r["id"], r["name"]) for r in rooms]))
    if not rooms:
        raise CloudError("На карте не найдено ни одной комнаты")
    return {"ok": True, "did": did, "name": device.get("name", ""), "rooms": rooms}


QR_LOGIN_URL = "https://account.xiaomi.com/longPolling/loginUrl"
QR_CALLBACK = "https://sts.api.io.mi.com/sts"
QR_USER_AGENT = "APP/com.xiaomi.mihome APPV/6.0.103 iosPassportSDK/3.9.0 iOS/14.4 miHSTS"
QR_MAX_AGE = 300  # столько живёт билет входа по данным сервера (поле timeout)
QR_STATE_NAME = re.compile(r"^xiaomimiio_qr_[0-9a-f]{16}\.json$")


def parse_start_json(text: str) -> dict:
    return json.loads(text.replace("&&&START&&&", ""))


def check_state_file(path: str) -> str:
    """Файл состояния: абсолютный путь вида .../xiaomimiio_qr_<hex>.json, не символическая ссылка."""
    if not isinstance(path, str) or not os.path.isabs(path) or not QR_STATE_NAME.match(os.path.basename(path)) \
            or os.path.islink(path):
        raise CloudError("Недопустимый файл состояния входа")
    return path


def write_state(path: str, data: dict):
    tmp = path + ".tmp"
    fd = os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    with os.fdopen(fd, "w") as f:
        json.dump(data, f)
    os.replace(tmp, path)


def read_state(path: str) -> dict:
    try:
        with open(path) as f:
            return json.load(f)
    except (OSError, ValueError):
        raise CloudError("Вход по QR-коду не начат или уже завершён, получите QR-код заново")


def qr_ticket() -> dict:
    """Запрашивает у Xiaomi билет входа и QR-код. Возвращает картинку, ссылку и данные для ожидания."""
    session = requests.Session()
    session.headers.update({"User-Agent": QR_USER_AGENT})
    log("запрос билета входа: GET %s" % QR_LOGIN_URL)
    started = time.time()
    try:
        resp = session.get(QR_LOGIN_URL, timeout=TIMEOUT, params={
            "_qrsize": "240", "qs": "%3Fsid%3Dxiaomiio%26_json%3Dtrue", "callback": QR_CALLBACK, "_hasLogo": "false",
            "sid": "xiaomiio", "serviceParam": "", "_locale": "ru_RU", "_dc": str(int(time.time() * 1000))})
    except requests.RequestException as e:
        log("запрос билета входа не выполнен: %s: %s" % (e.__class__.__name__, scrub(e)))
        raise
    log("ответ на запрос билета: " + describe_response(resp, time.time() - started))
    log_clock_skew(resp)
    if resp.status_code != 200 or "&&&START&&&" not in resp.text:
        raise CloudError(f"Ошибка ответа сервера входа (HTTP {resp.status_code})")
    data = parse_start_json(resp.text)
    if not data.get("qr") or not data.get("lp"):
        raise CloudError("Сервер входа не вернул QR-код")
    log("билет получен: lp=%s, qr=%s, срок %s с" % (safe_url(data["lp"]), safe_url(data["qr"]), data.get("timeout")))
    log_dns(urlparse(data["lp"]).hostname or "")
    started = time.time()
    image = session.get(data["qr"], timeout=TIMEOUT)
    log("картинка QR-кода: HTTP %d, %s, %d байт, за %.1f с" % (image.status_code, image.headers.get("Content-Type"), len(image.content), time.time() - started))
    image.raise_for_status()
    return {
        "qr_url": data["qr"],
        "qr_image": "data:%s;base64,%s" % (image.headers.get("Content-Type", "image/png").split(";")[0],
                                           base64.b64encode(image.content).decode()),
        "lp": data["lp"],
        "cookies": requests.utils.dict_from_cookiejar(session.cookies),
    }


def finish_login(session: requests.Session, resp) -> dict:
    """Ответ сервера ожидания -> данные сессии (userId, ssecurity, serviceToken)."""
    log("разбор ответа сервера ожидания: " + describe_response(resp))
    if resp.status_code != 200 or "&&&START&&&" not in resp.text:
        snippet = " ".join(resp.text.split())[:100] if resp.status_code != 200 else ""
        raise CloudError("Ошибка ответа сервера входа (HTTP %d%s)" % (resp.status_code, ": " + snippet if snippet else ""))
    data = parse_start_json(resp.text)
    log("в ответе есть: ssecurity=%s, userId=%s, location=%s, passToken=%s" % (
        "да" if data.get("ssecurity") else "нет", mask(data.get("userId")), safe_url(data.get("location")) if data.get("location") else "нет",
        "да" if data.get("passToken") else "нет"))
    if not data.get("ssecurity") or not data.get("location"):
        raise CloudError("Вход не подтверждён или QR-код истёк (код %s: %s)" % (
            data.get("code"), data.get("desc") or data.get("description") or data.get("result") or "без описания"))
    started = time.time()
    sts = session.get(data["location"], timeout=TIMEOUT)
    log("запрос serviceToken: " + describe_response(sts, time.time() - started, body=False)
        + "; cookie в ответе: %s; cookie сессии: %s" % (sorted(sts.cookies.keys()), sorted(session.cookies.keys())))
    token = sts.cookies.get("serviceToken") or session.cookies.get("serviceToken")
    if not token:
        raise CloudError("Облако не выдало serviceToken")
    log("serviceToken получен (%s), userId=%s" % (mask(token, 0), mask(data.get("userId"))))
    return {"user_id": str(data["userId"]), "ssecurity": data["ssecurity"], "service_token": token}


def wait_session(cookies: dict) -> requests.Session:
    session = requests.Session()
    session.headers.update({"User-Agent": QR_USER_AGENT})
    requests.utils.add_dict_to_cookiejar(session.cookies, cookies or {})
    return session


# Ответы, после которых запрос ожидания нужно повторить: сервер закрыл окно ожидания без подтверждения
QR_RETRY_STATUSES = (304, 502, 503, 504, 524)


def wait_for_login(lp: str, cookies: dict, deadline: float, on_response=None) -> dict:
    """Ждёт подтверждения входа до момента deadline, при необходимости переподключаясь к серверу ожидания.

    on_response(resp, elapsed) вызывается после каждого ответа сервера (для диагностики).
    """
    session = wait_session(cookies)
    failures = 0
    number = 0
    previous_status = None
    log("ожидание подтверждения: lp=%s, cookie=%s, до конца срока %.0f с" % (safe_url(lp), sorted((cookies or {}).keys()), deadline - time.time()))
    while True:
        remaining = deadline - time.time()
        if remaining <= 0:
            log("срок ожидания истёк, запросов было %d" % number)
            raise CloudError("QR-код не подтверждён за %d секунд" % QR_MAX_AGE)
        started = time.time()
        timeout = min(remaining + 10, QR_MAX_AGE + 15)
        number += 1
        if number <= 3:
            log("запрос ожидания #%d: GET %s, таймаут %.0f с" % (number, safe_url(lp), timeout))
        try:
            resp = session.get(lp, timeout=timeout)
        except requests.exceptions.Timeout:
            log("запрос ожидания #%d: таймаут клиента через %.1f с, повторяю" % (number, time.time() - started))
            continue
        except requests.RequestException as e:
            failures += 1
            log("запрос ожидания #%d: ошибка сети %s: %s (попытка %d из 5)" % (number, e.__class__.__name__, scrub(e), failures))
            if failures > 5:
                raise CloudError("Ошибка сети при ожидании входа: " + e.__class__.__name__)
            time.sleep(2)
            continue
        elapsed = time.time() - started
        if on_response:
            on_response(resp, elapsed)
        # Подробно: первые ответы и каждое изменение кода; дальше одна строка на каждый 10-й одинаковый ответ
        if number <= 3 or resp.status_code != previous_status:
            log("ответ на запрос ожидания #%d: %s" % (number, describe_response(resp, elapsed)))
        elif number % 10 == 0:
            log("запрос ожидания #%d: снова HTTP %d за %.1f с" % (number, resp.status_code, elapsed))
        previous_status = resp.status_code
        if resp.status_code in QR_RETRY_STATUSES:
            time.sleep(2)
            continue
        return finish_login(session, resp)


def python_executable() -> str:
    """Путь к интерпретатору для фонового процесса.

    Если процесс запущен без переменной PATH (так делает php-fpm с clear_env), sys.executable пуст,
    поэтому путь ищется отдельно.
    """
    if sys.executable and os.path.isfile(sys.executable):
        return sys.executable
    found = shutil.which("python3") or shutil.which("python")
    if found:
        return found
    for candidate in ("/usr/bin/python3", "/usr/local/bin/python3", "/opt/homebrew/bin/python3", "/bin/python3"):
        if os.path.isfile(candidate) and os.access(candidate, os.X_OK):
            return candidate
    raise CloudError("Не удалось определить путь к python3 для запуска фонового процесса ожидания входа")


def sweep_old_states(path: str, max_age: int = 1800):
    """Удаляет файлы незавершённых и забытых входов (в них могут лежать данные сессии)."""
    directory = os.path.dirname(path)
    try:
        names = os.listdir(directory)
    except OSError:
        return
    for name in names:
        full = os.path.join(directory, name)
        try:
            if QR_STATE_NAME.match(name) and not os.path.islink(full) and time.time() - os.path.getmtime(full) > max_age:
                os.remove(full)
        except OSError:
            pass


def cmd_qr_start() -> dict:
    cfg = json.load(sys.stdin)
    setup_log(cfg.get("log_file"), "qr-start")
    log("=" * 60)
    log("НАЧАЛО входа по QR-коду")
    log_environment()
    path = check_state_file(cfg.get("state_file"))
    log("файл состояния: " + path)
    sweep_old_states(path)
    ticket = qr_ticket()
    write_state(path, {"status": "waiting", "lp": ticket["lp"], "cookies": ticket["cookies"],
                       "qr_image": ticket["qr_image"], "created": int(time.time()), "pid": None,
                       "log_file": LOG["file"]})
    # Фоновый процесс держит одно непрерывное соединение ожидания, как это делает консольный вход
    kwargs = {"creationflags": 0x00000008 | 0x00000200} if os.name == "nt" else {"start_new_session": True}
    try:
        executable = python_executable()
        log("запуск фонового процесса ожидания: %s %s qr-wait" % (executable, os.path.abspath(__file__)))
        process = subprocess.Popen([executable, os.path.abspath(__file__), "qr-wait", path],
                                   stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, **kwargs)
        log("фоновый процесс запущен, pid=%d" % process.pid)
    except (OSError, CloudError) as e:
        log("НЕ УДАЛОСЬ запустить фоновый процесс: %s" % e)
        try:
            os.remove(path)
        except OSError:
            pass
        raise CloudError("Не удалось запустить фоновый процесс ожидания входа: %s" % (e if isinstance(e, CloudError) else
                                                                                       "%s (%s)" % (e.strerror or e.__class__.__name__, e.filename or "путь не определён")))
    return {"ok": True, "qr_url": ticket["qr_url"], "qr_image": ticket["qr_image"], "expires_in": QR_MAX_AGE}


def cmd_qr_wait() -> dict:
    path = check_state_file(sys.argv[2] if len(sys.argv) > 2 else "")
    state = read_state(path)
    setup_log(state.get("log_file"), "qr-wait")
    log("фоновый процесс ожидания стартовал: pid=%d, родитель=%d, sys.executable=%s" % (os.getpid(), os.getppid(), sys.executable or "(пусто)"))
    state.update(pid=os.getpid(), lp_connected=int(time.time()))
    write_state(path, state)
    deadline = int(state.get("created", time.time())) + QR_MAX_AGE + 10
    stats = {"requests": 0, "statuses": {}, "last_status": None, "last_elapsed": 0.0, "last_at": 0,
             "headers": {}, "request_headers": []}
    last_write = [0.0]

    def on_response(resp, elapsed):
        stats["requests"] += 1
        code = str(resp.status_code)
        stats["statuses"][code] = stats["statuses"].get(code, 0) + 1
        stats.update(last_status=resp.status_code, last_elapsed=round(elapsed, 1), last_at=int(time.time()))
        stats["headers"] = {k: v[:80] for k, v in resp.headers.items()
                            if k.lower() in ("server", "via", "x-cache", "cache-control", "etag", "last-modified", "age")}
        stats["request_headers"] = sorted(resp.request.headers.keys())
        if time.time() - last_write[0] >= 2:  # не чаще раза в 2 секунды
            last_write[0] = time.time()
            state["stats"] = stats
            write_state(path, state)

    try:
        result = {"status": "done", **wait_for_login(state["lp"], state.get("cookies"), deadline, on_response)}
        log("ВХОД ВЫПОЛНЕН: userId=%s" % mask(result.get("user_id")))
    except CloudError as e:
        result = {"status": "error", "error": str(e)}
        log("ВХОД НЕ ВЫПОЛНЕН: " + str(e))
    except requests.RequestException as e:
        result = {"status": "error", "error": "Ошибка сети при ожидании входа: " + e.__class__.__name__}
        log_exception("ожидании входа")
    except Exception as e:
        result = {"status": "error", "error": "Непредвиденная ошибка при ожидании входа: " + e.__class__.__name__}
        log_exception("ожидании входа")
    log("фоновый процесс завершён, статус=%s, запросов=%d, коды=%s" % (result["status"], stats["requests"], stats["statuses"]))
    state.update(result)
    state["stats"] = stats
    state["finished"] = int(time.time())
    write_state(path, state)
    return {"ok": True}


def process_alive(pid) -> bool:
    if not pid or os.name == "nt":
        return True
    try:
        os.kill(int(pid), 0)
        return True
    except ProcessLookupError:
        return False
    except Exception:
        return True


def describe_stats(stats, now: int) -> str:
    """Краткая сводка ответов сервера ожидания для страницы: сколько запросов и какие коды."""
    if not stats or not stats.get("requests"):
        return "ответов сервера ожидания пока нет (соединение открыто)"
    codes = ", ".join("%s x%d" % (code, count) for code, count in sorted(stats["statuses"].items()))
    text = "запросов к серверу ожидания: %d (ответы: %s), последний: HTTP %s за %s с, %d с назад" % (
        stats["requests"], codes, stats["last_status"], stats["last_elapsed"], max(0, now - int(stats.get("last_at", now))))
    if stats.get("headers"):
        text += "; заголовки: " + ", ".join("%s=%s" % kv for kv in sorted(stats["headers"].items()))
    return text


def cmd_qr_poll() -> dict:
    cfg = json.load(sys.stdin)
    setup_log(cfg.get("log_file"), "qr-poll")
    path = check_state_file(cfg.get("state_file"))
    try:
        state = read_state(path)
    except CloudError as e:
        log("опрос: %s (файл %s)" % (e, path))
        raise
    now = int(time.time())
    status = state.get("status")

    if status == "done":
        log("опрос: вход выполнен, выдаю данные сессии модулю и удаляю файл состояния")
        os.remove(path)
        return {"ok": True, "done": True, "user_id": state["user_id"], "ssecurity": state["ssecurity"],
                "service_token": state["service_token"]}
    error = None
    if status == "error":
        error = state.get("error") or "Вход не выполнен"
    elif now - int(state.get("created", now)) > QR_MAX_AGE + 30:
        error = "QR-код устарел, получите новый"
    elif state.get("pid") and not process_alive(state["pid"]):
        error = "Процесс ожидания входа завершился, получите QR-код заново"
    elif not state.get("pid") and now - int(state.get("created", now)) > 15:
        error = "Не удалось запустить процесс ожидания входа (python3 в фоне), получите QR-код заново"
    if error:
        log("опрос: ОШИБКА входа: %s; pid=%s, жив=%s, возраст %d с" % (
            error, state.get("pid"), process_alive(state.get("pid")), now - int(state.get("created", now))))
        os.remove(path)
        if state.get("stats") and state["stats"].get("requests"):
            error += " [" + describe_stats(state["stats"], now) + "]"
        raise CloudError(error)
    elapsed = now - int(state.get("created", now))
    if elapsed <= 4 or elapsed % 30 <= 2:  # не чаще раза в ~30 секунд
        log("опрос: ожидание, прошло %d с, pid=%s, %s" % (elapsed, state.get("pid"), describe_stats(state.get("stats"), now)))
    return {"ok": True, "pending": True, "elapsed": elapsed, "expires_in": max(0, QR_MAX_AGE - elapsed),
            "connected": bool(state.get("lp_connected")), "qr_image": state.get("qr_image", ""),
            "diag": describe_stats(state.get("stats"), now)}


def cmd_qr_login() -> dict:
    ticket = qr_ticket()
    print("Откройте ссылку (QR-код) и отсканируйте его в приложении Mi Home:", file=sys.stderr)
    print(ticket["qr_url"], file=sys.stderr)
    print("Жду подтверждения в приложении (до 5 минут)...", file=sys.stderr)
    return {"ok": True, **wait_for_login(ticket["lp"], ticket["cookies"], time.time() + QR_MAX_AGE)}


def main():
    command = sys.argv[1] if len(sys.argv) > 1 else "rooms"
    try:
        if command == "rooms":
            result = cmd_rooms()
        elif command == "qr-login":
            result = cmd_qr_login()
        elif command == "qr-start":
            result = cmd_qr_start()
        elif command == "qr-poll":
            result = cmd_qr_poll()
        elif command == "qr-wait":
            result = cmd_qr_wait()
        elif command == "version":
            result = {"ok": True}
        else:
            raise CloudError("Использование: dreame_rooms.py rooms|qr-start|qr-poll|qr-login")
    except CloudError as e:
        result = {"ok": False, "error": str(e)}
    except requests.RequestException as e:
        log_exception("команде " + command)
        result = {"ok": False, "error": "Ошибка сети: " + e.__class__.__name__}
    except Exception as e:
        log_exception("команде " + command)
        result = {"ok": False, "error": "Непредвиденная ошибка: " + e.__class__.__name__ + ": " + str(e)[:200]}
    if not result.get("ok") and command != "qr-wait":
        log("команда %s завершилась с ошибкой: %s" % (command, result.get("error")))
    result["version"] = HELPER_VERSION
    print(json.dumps(result, ensure_ascii=False))
    sys.exit(0 if result.get("ok") else 1)


if __name__ == "__main__":
    main()
