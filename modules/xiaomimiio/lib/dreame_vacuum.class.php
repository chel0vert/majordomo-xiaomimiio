<?php
/**
 * Управление пылесосом Dreame (dreame.vacuum.mc1808, Mi Robot Vacuum-Mop 1C) из модуля xiaomimiio и из сценариев MajorDoMo.
 *
 * Пример для сценария:
 *
 *   include_once(DIR_MODULES . 'xiaomimiio/lib/dreame_vacuum.class.php');
 *   $vacuum = DreameVacuum::find('Робот');   // название, id или IP устройства в модуле xiaomimiio
 *   if ($vacuum && !$vacuum->cleanRoom('Кухня')) {
 *       DebMes($vacuum->getLastError());
 *   }
 *
 * Команды ставятся в очередь модуля и уходят на устройство циклом cycle_xiaomimiio.
 * Описание значений и команд: modules/xiaomimiio/docs/dreame.vacuum.mc1808.md
 */
class DreameVacuum
{
    const MODEL = 'dreame.vacuum.mc1808';

    // Сколько секунд комната из команды модуля считается относящейся к начавшейся уборке (см. dropStaleCleaningRoom)
    const ROOM_FRESH_SECONDS = 600;

    // Результат runCommand()
    const RESULT_OK = 'ok';
    const RESULT_UNKNOWN = 'unknown';
    const RESULT_ERROR = 'error';

    private $device_id;
    private $module;
    private $last_error = '';

    /**
     * @param int $device_id id устройства в таблице miio_devices
     * @param xiaomimiio|null $module экземпляр модуля; если не передан, создаётся при первой отправке команды
     */
    public function __construct($device_id, $module = null)
    {
        $this->device_id = (int)$device_id;
        $this->module = $module;
    }

    /**
     * Находит пылесос в модуле по id, названию или IP-адресу. Возвращает null, если такого устройства нет
     * или это устройство другой модели.
     */
    public static function find($device, $module = null)
    {
        $device = trim((string)$device);
        if ($device === '') return null;

        if (ctype_digit($device)) {
            $where = "ID=" . (int)$device;
        } elseif (filter_var($device, FILTER_VALIDATE_IP)) {
            $where = "IP='" . DBSafe($device) . "'";
        } else {
            $where = "TITLE='" . DBSafe($device) . "'";
        }
        $rec = SQLSelectOne("SELECT ID, DEVICE_TYPE FROM miio_devices WHERE " . $where . " AND DEVICE_TYPE='" . self::MODEL . "'");
        if (!$rec || empty($rec['ID']) || $rec['DEVICE_TYPE'] != self::MODEL) return null;

        return new self($rec['ID'], $module);
    }

    public function getId()
    {
        return $this->device_id;
    }

    public function getLastError()
    {
        return $this->last_error;
    }

    /* ---------- Команды управления ---------- */

    /** Начать уборку */
    public function start()
    {
        if (!$this->sendAction(self::buildAction('app_start', 18, 1, array(array('piid' => 1, 'value' => 2))))) {
            return false;
        }
        $this->clearCleaningRoom();
        return true;
    }

    /** Остановить уборку */
    public function stop()
    {
        return $this->sendAction(self::buildAction('app_stop', 18, 2, array()));
    }

    /** Вернуться на базу (зарядка) */
    public function goHome()
    {
        return $this->sendAction(self::buildAction('app_charge', 2, 1, array()));
    }

    /** Подать звуковой сигнал, чтобы найти пылесос */
    public function locate()
    {
        return $this->sendAction(self::buildAction('find_me', 17, 1, null));
    }

    /**
     * Уборка комнаты по id или названию из списка комнат (getRooms). Убирается прямоугольник, ограничивающий комнату.
     */
    public function cleanRoom($room)
    {
        $found = $this->findRoom($room);
        if ($found === null || $found['zone'] == '') {
            return $this->fail('Комната "' . trim((string)$room) . '" не найдена в списке комнат, сначала получите комнаты на вкладке «Комнаты»');
        }
        if (!$this->sendAction(self::zoneAction($found['zone']))) {
            return false;
        }
        $this->setCleaningRoom($found);
        return true;
    }

    /**
     * Уборка прямоугольной зоны в координатах карты (мм): строка "x1,y1,x2,y2" или массив из четырёх чисел.
     */
    public function cleanZone($zone)
    {
        if (is_array($zone)) {
            $zone = implode(',', $zone);
        }
        $zone = preg_replace('/\s+/', '', (string)$zone);
        if (!preg_match('/^-?\d+,-?\d+,-?\d+,-?\d+$/', $zone)) {
            return $this->fail('Зона должна быть задана как x1,y1,x2,y2 (целые числа)');
        }
        if (!$this->sendAction(self::zoneAction($zone))) {
            return false;
        }
        $this->clearCleaningRoom();
        return true;
    }

    /**
     * Выполняет команду из метрики command: app_start, app_stop, app_charge, go_home, find_me, start_sweep, stop_sweep,
     * zoned_clean:x1,y1,x2,y2, clean_room:ID|Название.
     * Возвращает RESULT_OK, RESULT_ERROR (причина в getLastError()) или RESULT_UNKNOWN, если команда не распознана.
     */
    public function runCommand($value)
    {
        $value = trim((string)$value);

        $action = self::simpleAction($value);
        if ($action !== null) {
            if (!$this->sendAction($action)) {
                return self::RESULT_ERROR;
            }
            if ($value == 'app_start' || $value == 'start_sweep') {
                $this->clearCleaningRoom();
            }
            return self::RESULT_OK;
        }
        if (preg_match('/^zoned_clean:(.+)$/su', $value, $m)) {
            return $this->cleanZone($m[1]) ? self::RESULT_OK : self::RESULT_ERROR;
        }
        if (preg_match('/^clean_room:(.+)$/su', $value, $m)) {
            return $this->cleanRoom(trim($m[1])) ? self::RESULT_OK : self::RESULT_ERROR;
        }
        return self::RESULT_UNKNOWN;
    }

    /* ---------- Комнаты ---------- */

    /**
     * Комнаты из метрики rooms: [{"id","name","area","zone","neighbors"}]
     */
    public function getRooms()
    {
        $rec = SQLSelectOne("SELECT VALUE FROM miio_commands WHERE DEVICE_ID=" . $this->device_id . " AND TITLE='rooms'");
        if (!$rec) return array();
        $rooms = json_decode($rec['VALUE'], true);
        return is_array($rooms) ? $rooms : array();
    }

    /** Сохраняет список комнат в метрику rooms */
    public function saveRooms($rooms)
    {
        $this->getModule()->processCommand($this->device_id, 'rooms', json_encode(array_values($rooms), JSON_UNESCAPED_UNICODE));
    }

    /** Комната по id или названию (регистр не важен), null если такой нет */
    public function findRoom($room)
    {
        $room = trim((string)$room);
        if ($room === '') return null;
        $lower = function_exists('mb_strtolower') ? 'mb_strtolower' : 'strtolower';
        foreach ($this->getRooms() as $r) {
            if ((string)$r['id'] === $room || ($r['name'] != '' && $lower($r['name']) === $lower($room))) {
                return $r;
            }
        }
        return null;
    }

    /* ---------- Комната, которую убирает пылесос ---------- */

    /**
     * Комната, уборку которой запустил модуль (array('id' => int, 'name' => string)) или null, если уборка запущена не
     * командой «убрать комнату» (весь дом, зона, приложение Mi Home, кнопка на корпусе).
     * Название берётся из списка комнат, а если его нет, то 'Комната N'.
     */
    public function getCleaningRoom()
    {
        $id = $this->getMetric('cleaning_room_id');
        if ($id === null || $id === '') return null;
        $name = (string)$this->getMetric('cleaning_room');
        return array('id' => (int)$id, 'name' => $name !== '' ? $name : 'Комната ' . (int)$id);
    }

    /** Запоминает комнату в метриках cleaning_room_id, cleaning_room и cleaning_room_at */
    private function setCleaningRoom($room)
    {
        $module = $this->getModule();
        $module->processCommand($this->device_id, 'cleaning_room_id', (int)$room['id']);
        $module->processCommand($this->device_id, 'cleaning_room', (string)$room['name']);
        $module->processCommand($this->device_id, 'cleaning_room_at', date('Y-m-d H:i:s'));
    }

    /** Забывает комнату: следующая уборка (весь дом, зона) не относится к ней */
    public function clearCleaningRoom()
    {
        if ($this->getCleaningRoom() === null) return;
        $module = $this->getModule();
        $module->processCommand($this->device_id, 'cleaning_room_id', '');
        $module->processCommand($this->device_id, 'cleaning_room', '');
    }

    /**
     * Забывает комнату, если команда уборки была отправлена давно: уборку, которая началась позже, запустили не из модуля.
     * Возвращает true, если комната была забыта.
     */
    public function dropStaleCleaningRoom()
    {
        if ($this->getCleaningRoom() === null) return false;
        $at = strtotime((string)$this->getMetric('cleaning_room_at'));
        if ($at !== false && $at > 0 && (time() - $at) <= self::ROOM_FRESH_SECONDS) return false;
        $this->clearCleaningRoom();
        return true;
    }

    /** Текущее значение метрики устройства (state_code, battery, online и др.) или null, если метрики ещё нет */
    public function getMetric($title)
    {
        $rec = SQLSelectOne("SELECT VALUE FROM miio_commands WHERE DEVICE_ID=" . $this->device_id . " AND TITLE='" . $title . "'");
        return $rec ? $rec['VALUE'] : null;
    }

    /* ---------- Формирование действий ---------- */

    /** Действие start-clean (siid 18, aiid 1) для уборки прямоугольной зоны "x1,y1,x2,y2" */
    public static function zoneAction($zone)
    {
        return self::buildAction('zoned_clean', 18, 1, array(
            array('piid' => 1, 'value' => 19),
            array('piid' => 21, 'value' => $zone),
        ));
    }

    /** Действие по имени простой команды или null */
    public static function simpleAction($name)
    {
        switch ($name) {
            case 'app_start':
                return self::buildAction('app_start', 18, 1, array(array('piid' => 1, 'value' => 2)));
            case 'app_stop':
                return self::buildAction('app_stop', 18, 2, array());
            case 'app_charge':
            case 'go_home':
                return self::buildAction($name, 2, 1, array());
            case 'find_me':
                return self::buildAction('find_me', 17, 1, null);
            case 'start_sweep':
                return self::buildAction('start_sweep', 3, 1, array());
            case 'stop_sweep':
                return self::buildAction('stop_sweep', 3, 2, array());
        }
        return null;
    }

    public static function buildAction($did, $siid, $aiid, $in)
    {
        $action = array('did' => $did, 'siid' => $siid, 'aiid' => $aiid);
        if ($in !== null) {
            $action['in'] = $in;
        }
        return json_encode($action);
    }

    /* ---------- Внутреннее ---------- */

    private function getModule()
    {
        if ($this->module === null) {
            if (!class_exists('xiaomimiio', false)) {
                include_once(dirname(dirname(__FILE__)) . '/xiaomimiio.class.php');
            }
            $this->module = new xiaomimiio();
        }
        return $this->module;
    }

    /** Ставит действие в очередь модуля, если у устройства заданы IP-адрес и токен */
    private function sendAction($action_json)
    {
        $dev = SQLSelectOne("SELECT ID, IP, TOKEN, DEVICE_TYPE FROM miio_devices WHERE ID=" . $this->device_id);
        if (!$dev || $dev['DEVICE_TYPE'] != self::MODEL) {
            return $this->fail('Устройство ' . $this->device_id . ' не найдено или это не ' . self::MODEL);
        }
        if ($dev['IP'] == '' || $dev['TOKEN'] == '') {
            return $this->fail('У устройства не заданы IP-адрес и токен miIO, команда не может быть отправлена');
        }
        $this->last_error = '';
        $this->getModule()->addToQueue($this->device_id, 'action', $action_json);
        return true;
    }

    private function fail($message)
    {
        $this->last_error = $message;
        return false;
    }
}
