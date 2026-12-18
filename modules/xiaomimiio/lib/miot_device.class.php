<?php
/**
 * Базовый класс управления устройством модуля xiaomimiio из модуля и из сценариев MajorDoMo.
 *
 * Потомки (DreameVacuum, AirFryer, AirPurifier4Lite) описывают модели устройства (models()) и свои команды.
 * Общее здесь: поиск устройства в модуле, постановка команд в очередь (цикл cycle_xiaomimiio отправит их на устройство),
 * чтение метрик и причина последнего отказа.
 *
 * Пример для сценария:
 *
 *   include_once(DIR_MODULES . 'xiaomimiio/lib/air_fryer.class.php');
 *   $fryer = AirFryer::find('Фритюрница');   // название, id или IP устройства в модуле xiaomimiio
 *   if ($fryer && !$fryer->startCooking('upper', 15, 180)) {
 *       DebMes($fryer->getLastError());
 *   }
 */
abstract class MiotDevice
{
    // Результат runCommand()
    const RESULT_OK = 'ok';
    const RESULT_UNKNOWN = 'unknown';
    const RESULT_ERROR = 'error';

    protected $device_id;
    protected $module;
    protected $last_error = '';
    private $model = null;

    /** Идентификаторы моделей устройства (поле DEVICE_TYPE в модуле) */
    abstract public static function models();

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
     * Запросы опроса устройства (группы свойств для get_properties, в каждой array('did', 'siid', 'piid')).
     * Потомки, опрос которых описан классом, переопределяют метод.
     */
    public static function pollRequests($model, $size = 10)
    {
        return array();
    }

    /**
     * Находит устройство в модуле по id, названию или IP-адресу. Возвращает null, если такого устройства нет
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
        $rec = SQLSelectOne("SELECT ID, DEVICE_TYPE FROM miio_devices WHERE " . $where . " AND " . static::typeFilter());
        if (!$rec || empty($rec['ID']) || !in_array($rec['DEVICE_TYPE'], static::models(), true)) return null;

        return new static($rec['ID'], $module);
    }

    /** Условие SQL по моделям устройства: DEVICE_TYPE IN ('...', '...') */
    protected static function typeFilter()
    {
        $types = array();
        foreach (static::models() as $model) {
            $types[] = "'" . DBSafe($model) . "'";
        }
        return "DEVICE_TYPE IN (" . implode(',', $types) . ")";
    }

    public function getId()
    {
        return $this->device_id;
    }

    public function getLastError()
    {
        return $this->last_error;
    }

    /** Модель устройства (DEVICE_TYPE) или пустая строка */
    public function getModel()
    {
        if ($this->model === null) {
            $rec = SQLSelectOne("SELECT DEVICE_TYPE FROM miio_devices WHERE ID=" . $this->device_id);
            $this->model = $rec ? (string)$rec['DEVICE_TYPE'] : '';
        }
        return $this->model;
    }

    /** Текущее значение метрики устройства (например state_code, battery, online) или null, если метрики ещё нет */
    public function getMetric($title)
    {
        $rec = SQLSelectOne("SELECT VALUE FROM miio_commands WHERE DEVICE_ID=" . $this->device_id . " AND TITLE='" . DBSafe($title) . "'");
        return $rec ? $rec['VALUE'] : null;
    }

    protected function getModule()
    {
        if ($this->module === null) {
            if (!class_exists('xiaomimiio', false)) {
                include_once(dirname(dirname(__FILE__)) . '/xiaomimiio.class.php');
            }
            $this->module = new xiaomimiio();
        }
        return $this->module;
    }

    /** Ставит действие (action) в очередь модуля, если у устройства заданы IP-адрес и токен */
    protected function sendAction($action_json)
    {
        return $this->enqueue('action', $action_json);
    }

    /** Ставит запись свойств (set_properties) в очередь модуля, $properties - список array('did', 'siid', 'piid', 'value') */
    protected function sendProperties($properties)
    {
        return $this->enqueue('set_properties', json_encode($properties));
    }

    private function enqueue($method, $data)
    {
        $dev = SQLSelectOne("SELECT ID, IP, TOKEN, DEVICE_TYPE FROM miio_devices WHERE ID=" . $this->device_id);
        if (!$dev || !in_array($dev['DEVICE_TYPE'], static::models(), true)) {
            return $this->fail('Устройство ' . $this->device_id . ' не найдено или это не ' . implode('/', static::models()));
        }
        if ($dev['IP'] == '' || $dev['TOKEN'] == '') {
            return $this->fail('У устройства не заданы IP-адрес и токен miIO, команда не может быть отправлена');
        }
        $this->last_error = '';
        $this->getModule()->addToQueue($this->device_id, $method, $data);
        return true;
    }

    protected function fail($message)
    {
        $this->last_error = $message;
        return false;
    }
}
