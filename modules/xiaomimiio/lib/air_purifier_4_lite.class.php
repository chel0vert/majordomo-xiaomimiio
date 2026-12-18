<?php
/**
 * Управление очистителем воздуха Mijia Air Purifier 4 Lite (zhimi.airp.rma3) из модуля xiaomimiio и из сценариев MajorDoMo.
 *
 * Пример для сценария:
 *
 *   include_once(DIR_MODULES . 'xiaomimiio/lib/air_purifier_4_lite.class.php');
 *   $purifier = AirPurifier4Lite::find('Очиститель');   // название, id или IP устройства в модуле xiaomimiio
 *   if ($purifier && (int)$purifier->getPm25() > 35) {
 *       $purifier->turnOn();
 *       $purifier->setMode('favorite');
 *       $purifier->setFavoriteLevel(10);
 *   }
 *
 * Команды ставятся в очередь модуля и уходят на устройство циклом cycle_xiaomimiio.
 * Описание метрик и значений: modules/xiaomimiio/docs/zhimi.airp.rma3.md
 */
include_once(dirname(__FILE__) . '/miot_device.class.php');

class AirPurifier4Lite extends MiotDevice
{
    const MODEL = 'zhimi.airp.rma3';

    // Режимы работы (метрика mode) и их значения в устройстве
    private static $modes = array('auto' => 0, 'silent' => 1, 'favorite' => 2);
    // Яркость экрана (метрика led_b): у этой модели 0 - экран выключен, 1 - тусклый, 2 - обычный
    private static $screen = array('off' => 0, 'dim' => 1, 'bright' => 2);

    public static function models()
    {
        return array(self::MODEL);
    }

    /* ---------- Свойства устройства ---------- */

    /** Соответствие метрик модуля и MIoT-свойств (siid, piid): array(метрика => array(siid, piid)) */
    public static function properties()
    {
        return array(
            'power' => array(2, 1),
            'fault' => array(2, 2),
            'mode' => array(2, 4),
            'humidity' => array(3, 1),
            'aqi' => array(3, 4),
            'temperature' => array(3, 7),
            'air_quality' => array(3, 8),
            'filter_life' => array(4, 1),
            'filter_hours_used' => array(4, 3),
            'filter_left_days' => array(4, 4),
            'buzzer' => array(6, 1),
            'led_b' => array(7, 2),
            'child_lock' => array(8, 1),
            'favorite_level' => array(11, 1),
        );
    }

    /** Запросы опроса устройства: группы свойств для get_properties, в каждой array('did', 'siid', 'piid') */
    public static function pollRequests($model = null, $size = 10)
    {
        $props = array();
        foreach (self::properties() as $did => $id) {
            $props[] = array('did' => $did, 'siid' => $id[0], 'piid' => $id[1]);
        }
        return array_chunk($props, $size);
    }

    /**
     * Запись метрики по её имени (так записывает значения модуль): power, buzzer, child_lock (0/1), favorite_level (0-14),
     * mode (auto, silent, favorite), led_b (off, dim, bright). Неизвестное значение mode и led_b заменяется на auto и bright.
     * Возвращает false, если метрика не записываемая.
     */
    public function setProperty($title, $value)
    {
        $props = self::properties();
        if (!isset($props[$title])) {
            return $this->fail('Метрика "' . $title . '" не существует у этого очистителя');
        }

        switch ($title) {
            case 'power':
            case 'buzzer':
            case 'child_lock':
                $value = $value ? true : false;
                break;
            case 'favorite_level':
                $value = max(0, min(14, (int)$value));
                break;
            case 'mode':
                $value = isset(self::$modes[(string)$value]) ? self::$modes[(string)$value] : 0;
                break;
            case 'led_b':
                $value = isset(self::$screen[(string)$value]) ? self::$screen[(string)$value] : 2;
                break;
            default:
                return $this->fail('Метрика "' . $title . '" доступна только для чтения');
        }

        return $this->sendProperties(array(array('did' => $title, 'siid' => $props[$title][0], 'piid' => $props[$title][1], 'value' => $value)));
    }

    /* ---------- Управление ---------- */

    public function turnOn()
    {
        return $this->setProperty('power', true);
    }

    public function turnOff()
    {
        return $this->setProperty('power', false);
    }

    /** Режим работы: 'auto', 'silent' (ночной) или 'favorite' (скорость задаёт setFavoriteLevel) */
    public function setMode($mode)
    {
        $mode = strtolower(trim((string)$mode));
        if (!isset(self::$modes[$mode])) {
            return $this->fail('Режим должен быть auto, silent или favorite');
        }
        return $this->setProperty('mode', $mode);
    }

    /** Скорость вентилятора в режиме favorite, 0-14 (значения вне диапазона приводятся к границам) */
    public function setFavoriteLevel($level)
    {
        return $this->setProperty('favorite_level', $level);
    }

    /** Яркость экрана: 'off', 'dim' или 'bright' */
    public function setScreenBrightness($level)
    {
        $level = strtolower(trim((string)$level));
        if (!isset(self::$screen[$level])) {
            return $this->fail('Яркость экрана должна быть off, dim или bright');
        }
        return $this->setProperty('led_b', $level);
    }

    /** Звуковой сигнал */
    public function setBuzzer($on)
    {
        return $this->setProperty('buzzer', $on);
    }

    /** Блокировка физических кнопок */
    public function setChildLock($on)
    {
        return $this->setProperty('child_lock', $on);
    }

    /* ---------- Состояние ---------- */

    /** Включён ли очиститель (null, если метрика ещё не получена) */
    public function isOn()
    {
        $value = $this->getMetric('power');
        return ($value === null || $value === '') ? null : (bool)(int)$value;
    }

    /** Режим работы: auto, silent, favorite или null */
    public function getMode()
    {
        $value = $this->getMetric('mode');
        return ($value === null || $value === '') ? null : (string)$value;
    }

    /** Концентрация частиц PM2.5, мкг/м3, или null */
    public function getPm25()
    {
        return $this->numericMetric('aqi');
    }

    /** Относительная влажность, %, или null */
    public function getHumidity()
    {
        return $this->numericMetric('humidity');
    }

    /** Температура воздуха, градусы Цельсия, или null */
    public function getTemperature()
    {
        return $this->numericMetric('temperature');
    }

    /** Остаток ресурса фильтра, %, или null */
    public function getFilterLife()
    {
        return $this->numericMetric('filter_life');
    }

    /** Оценка качества воздуха: 0 отличное, 1 хорошее, 2 лёгкое загрязнение, 3 умеренное, 4 сильное, 5 тяжёлое (или null) */
    public function getAirQuality()
    {
        $value = $this->numericMetric('air_quality');
        return $value === null ? null : (int)$value;
    }

    private function numericMetric($title)
    {
        $value = $this->getMetric($title);
        return ($value === null || $value === '' || !is_numeric($value)) ? null : $value + 0;
    }
}
