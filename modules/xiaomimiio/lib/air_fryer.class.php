<?php
/**
 * Управление Xiaomi Smart Double Stack Air Fryer 12L (xiaomi.fryer.jl12, jl12w, jl12m) из модуля xiaomimiio и из сценариев MajorDoMo.
 *
 * У фритюрницы две корзины: 'upper' (верхняя) и 'lower' (нижняя). Время везде в минутах, температура в градусах Цельсия.
 *
 * Пример для сценария:
 *
 *   include_once(DIR_MODULES . 'xiaomimiio/lib/air_fryer.class.php');
 *   $fryer = AirFryer::find('Фритюрница');          // название, id или IP устройства в модуле xiaomimiio
 *   if ($fryer && !$fryer->startCooking('upper', 15, 180)) {
 *       DebMes($fryer->getLastError());
 *   }
 *
 * Команды ставятся в очередь модуля и уходят на устройство циклом cycle_xiaomimiio.
 * Описание метрик и значений: modules/xiaomimiio/docs/xiaomi.fryer.jl12.md
 */
include_once(dirname(__FILE__) . '/miot_device.class.php');

class AirFryer extends MiotDevice
{
    const BASKET_UPPER = 'upper';
    const BASKET_LOWER = 'lower';

    // Рецепт ручного режима
    const RECIPE_MANUAL = 'M11';

    public static function models()
    {
        return array('xiaomi.fryer.jl12', 'xiaomi.fryer.jl12w', 'xiaomi.fryer.jl12m');
    }

    /* ---------- Свойства устройства ---------- */

    /**
     * Соответствие метрик модуля и MIoT-свойств (siid, piid): array(метрика => array(siid, piid)).
     * У ревизии jl12m свойства общего сервиса (siid 2) сдвинуты на один piid.
     */
    public static function properties($model)
    {
        $shift = ($model == 'xiaomi.fryer.jl12m') ? -1 : 0;
        $props = array(
            'fault' => array(2, 3),
            'auto_keep_warm' => array(2, 19),
            'end_cooking_together' => array(2, 22),
            'on' => array(2, 24 + $shift),
            'left_time' => array(2, 25 + $shift),
            'device_status' => array(2, 26 + $shift),
            'current_pot' => array(8, 1),
            'upper_shake' => array(8, 2),
            'lower_shake' => array(8, 3),
            'dual_baskets' => array(8, 4),
        );
        $basket = array(
            'status' => 2,
            'mode' => 3,
            'target_time' => 4,
            'left_time' => 5,
            'target_temperature' => 6,
            'recipe_id' => 7,
            'turn_pot' => 8,
            'turn_pot_config' => 9,
            'keep_warm' => 10,
            'reservation_left_time' => 11,
            'fault' => 12,
            'basket_mode' => 13,
        );
        foreach (array('upper' => 6, 'lower' => 7) as $prefix => $siid) {
            foreach ($basket as $name => $piid) {
                $props[$prefix . '_' . $name] = array($siid, $piid);
            }
        }
        return $props;
    }

    /**
     * Запросы опроса устройства: список групп свойств для get_properties, в каждой array('did', 'siid', 'piid').
     * Устройство отвечает на ограниченное число свойств за один запрос.
     */
    public static function pollRequests($model, $size = 10)
    {
        $props = array();
        foreach (self::properties($model) as $did => $id) {
            $props[] = array('did' => $did, 'siid' => $id[0], 'piid' => $id[1]);
        }
        return array_chunk($props, $size);
    }

    /**
     * Запись метрики по её имени (так записывает значения модуль). Возвращает false, если метрика не записываемая.
     * Границы: время 0-1440 мин, температура 0-300 C, current_pot 1-4.
     */
    public function setProperty($title, $value)
    {
        $props = self::properties($this->getModel());
        if (!isset($props[$title])) {
            return $this->fail('Метрика "' . $title . '" не существует у этой фритюрницы');
        }

        $bool_props = array('on', 'auto_keep_warm', 'end_cooking_together', 'upper_shake', 'lower_shake', 'dual_baskets',
            'upper_turn_pot_config', 'lower_turn_pot_config', 'upper_keep_warm', 'lower_keep_warm');
        $int_props = array(
            'current_pot' => array(1, 4),
            'upper_target_time' => array(0, 1440),
            'lower_target_time' => array(0, 1440),
            'upper_target_temperature' => array(0, 300),
            'lower_target_temperature' => array(0, 300),
        );

        if (in_array($title, $bool_props, true)) {
            $value = $value ? true : false;
        } elseif (isset($int_props[$title])) {
            $value = max($int_props[$title][0], min($int_props[$title][1], (int)$value));
        } else {
            return $this->fail('Метрика "' . $title . '" доступна только для чтения');
        }

        return $this->sendProperties(array(array('did' => $title, 'siid' => $props[$title][0], 'piid' => $props[$title][1], 'value' => $value)));
    }

    /* ---------- Питание и настройки ---------- */

    public function turnOn()
    {
        return $this->setProperty('on', true);
    }

    public function turnOff()
    {
        return $this->setProperty('on', false);
    }

    /** Заданное время готовки корзины, минуты (0-1440) */
    public function setTargetTime($basket, $minutes)
    {
        $basket = $this->basketName($basket);
        return $basket === null ? false : $this->setProperty($basket . '_target_time', $minutes);
    }

    /** Заданная температура корзины, градусы (0-300) */
    public function setTargetTemperature($basket, $celsius)
    {
        $basket = $this->basketName($basket);
        return $basket === null ? false : $this->setProperty($basket . '_target_temperature', $celsius);
    }

    /** Подогрев после текущей готовки в корзине */
    public function setKeepWarm($basket, $on)
    {
        $basket = $this->basketName($basket);
        return $basket === null ? false : $this->setProperty($basket . '_keep_warm', $on);
    }

    /** Напоминание перемешать продукты при готовке в корзине */
    public function setTurnReminder($basket, $on)
    {
        $basket = $this->basketName($basket);
        return $basket === null ? false : $this->setProperty($basket . '_turn_pot_config', $on);
    }

    /** Автоматический подогрев после окончания готовки */
    public function setAutoKeepWarm($on)
    {
        return $this->setProperty('auto_keep_warm', $on);
    }

    /** Закончить готовку в обеих корзинах одновременно */
    public function setEndCookingTogether($on)
    {
        return $this->setProperty('end_cooking_together', $on);
    }

    /** Используемая корзина: 1 - верхняя, 2 - нижняя, 3 - обе, 4 - два разных рецепта */
    public function selectPot($pot)
    {
        return $this->setProperty('current_pot', $pot);
    }

    /** Режим двух корзин */
    public function setDualBaskets($on)
    {
        return $this->setProperty('dual_baskets', $on);
    }

    /* ---------- Готовка ---------- */

    /**
     * Запуск готовки в корзине. Время и температура, если не указаны, берутся из заданных в корзине (метрики target_time и
     * target_temperature). Подогрев и напоминание о перемешивании берутся из текущих настроек корзины.
     *
     * @param string $basket 'upper' или 'lower'
     * @param int|null $minutes 1-1440
     * @param int|null $temperature 1-300
     * @param string $recipe рецепт: M11 - ручной режим, M.. - встроенные программы, C.. - облачные рецепты
     */
    public function startCooking($basket, $minutes = null, $temperature = null, $recipe = self::RECIPE_MANUAL)
    {
        $basket = $this->basketName($basket);
        if ($basket === null) return false;

        $time = ($minutes !== null && $minutes !== '') ? (int)$minutes : (int)$this->getMetric($basket . '_target_time');
        $temp = ($temperature !== null && $temperature !== '') ? (int)$temperature : (int)$this->getMetric($basket . '_target_temperature');
        $recipe = (string)$recipe;
        if ($time < 1 || $time > 1440 || $temp < 1 || $temp > 300) {
            return $this->fail("Для запуска нужны время 1-1440 мин и температура 1-300 C, получено $time мин / $temp C");
        }
        if (!preg_match('/^[A-Za-z0-9_\-]{1,40}$/', $recipe)) {
            return $this->fail('Недопустимый идентификатор рецепта');
        }

        return $this->sendAction(json_encode(array(
            'did' => $basket . '_start',
            'siid' => ($basket == self::BASKET_UPPER) ? 6 : 7,
            'aiid' => 5,
            'in' => array(
                array('piid' => 4, 'value' => $time),
                array('piid' => 6, 'value' => $temp),
                array('piid' => 7, 'value' => $recipe),
                array('piid' => 10, 'value' => $this->getMetric($basket . '_keep_warm') ? true : false),
                array('piid' => 11, 'value' => 0),
                array('piid' => 13, 'value' => 0),
                array('piid' => 9, 'value' => $this->getMetric($basket . '_turn_pot_config') ? true : false),
            ),
        )));
    }

    /** Пауза: $scope 'upper', 'lower' или 'all' (обе корзины) */
    public function pause($scope = 'all')
    {
        return $this->basketAction('pause', $scope);
    }

    /** Продолжить готовку: $scope 'upper', 'lower' или 'all' */
    public function resume($scope = 'all')
    {
        return $this->basketAction('resume', $scope);
    }

    /** Остановить готовку: $scope 'upper', 'lower' или 'all' */
    public function cancel($scope = 'all')
    {
        return $this->basketAction('cancel', $scope);
    }

    /**
     * Выполняет команду из метрики command:
     *   {upper|lower}_start[:минуты[:температура[:рецепт]]], {upper|lower|all}_{pause|resume|cancel}.
     * Возвращает RESULT_OK, RESULT_ERROR (причина в getLastError()) или RESULT_UNKNOWN, если команда не распознана.
     */
    public function runCommand($value)
    {
        $parts = explode(':', trim((string)$value));
        $cmd = array_shift($parts);

        if (preg_match('/^(upper|lower)_start$/', $cmd, $m)) {
            $minutes = (isset($parts[0]) && $parts[0] !== '') ? $parts[0] : null;
            $temperature = (isset($parts[1]) && $parts[1] !== '') ? $parts[1] : null;
            // Рецепт, не прошедший проверку, заменяется ручным режимом (как и раньше для команд из метрики)
            $recipe = (isset($parts[2]) && preg_match('/^[A-Za-z0-9_\-]{1,40}$/', $parts[2])) ? $parts[2] : self::RECIPE_MANUAL;
            return $this->startCooking($m[1], $minutes, $temperature, $recipe) ? self::RESULT_OK : self::RESULT_ERROR;
        }
        if (preg_match('/^(upper|lower|all)_(pause|resume|cancel)$/', $cmd, $m)) {
            return $this->basketAction($m[2], $m[1], $cmd) ? self::RESULT_OK : self::RESULT_ERROR;
        }
        return self::RESULT_UNKNOWN;
    }

    /* ---------- Состояние ---------- */

    /** Статус корзины (код 0-17, см. statusText) или null, если метрика ещё не получена */
    public function getStatus($basket)
    {
        $basket = $this->basketName($basket);
        if ($basket === null) return null;
        $status = $this->getMetric($basket . '_status');
        return ($status === null || $status === '') ? null : (int)$status;
    }

    /** Текст статуса корзины на русском или пустая строка */
    public function getStatusText($basket)
    {
        $status = $this->getStatus($basket);
        return $status === null ? '' : self::statusText($status);
    }

    /** Оставшееся время готовки корзины, минуты, или null */
    public function getLeftTime($basket)
    {
        $basket = $this->basketName($basket);
        if ($basket === null) return null;
        $left = $this->getMetric($basket . '_left_time');
        return ($left === null || $left === '') ? null : (int)$left;
    }

    /** Идёт ли готовка в корзине (или в любой, если корзина не указана) */
    public function isCooking($basket = null)
    {
        foreach ($basket === null ? array('upper', 'lower') : array($basket) as $b) {
            if ($this->getStatus($b) === 3) return true;
        }
        return false;
    }

    public static function statusText($status)
    {
        $texts = array(
            0 => 'выключена', 1 => 'ожидание', 2 => 'отложенный старт', 3 => 'готовка', 4 => 'пауза',
            5 => 'пауза, корзина выдвинута', 6 => 'подогрев', 7 => 'подогрев завершён', 8 => 'готовка завершена',
            9 => 'ожидание начала готовки', 10 => 'ожидание паузы', 11 => 'остывание', 12 => 'остывание завершено',
            13 => 'готовка отменена', 14 => 'подогрев отменён', 15 => 'остывание отменено', 16 => 'ожидание в сети',
            17 => 'готовка отменена',
        );
        return isset($texts[(int)$status]) ? $texts[(int)$status] : 'неизвестно (' . (int)$status . ')';
    }

    /* ---------- Внутреннее ---------- */

    /** 'upper' или 'lower' (регистр не важен), иначе null и причина в getLastError() */
    private function basketName($basket)
    {
        $basket = strtolower(trim((string)$basket));
        if ($basket === self::BASKET_UPPER || $basket === self::BASKET_LOWER) {
            return $basket;
        }
        $this->fail('Корзина должна быть "upper" (верхняя) или "lower" (нижняя)');
        return null;
    }

    /**
     * Действие паузы, продолжения или отмены (сервис customize, siid 8).
     * Для обеих корзин ('all') уходят два действия с параметром double-pot-sync = 1, для одной корзины с 0.
     */
    private function basketAction($action, $scope, $did = null)
    {
        $scope = strtolower(trim((string)$scope));
        if (!in_array($scope, array('upper', 'lower', 'all'), true)) {
            return $this->fail('Корзина должна быть "upper", "lower" или "all"');
        }
        $aiids = array('pause' => array(1, 2), 'resume' => array(3, 4), 'cancel' => array(5, 6));
        $upper = $aiids[$action][0];
        $lower = $aiids[$action][1];
        $targets = ($scope == 'upper') ? array($upper) : (($scope == 'lower') ? array($lower) : array($upper, $lower));
        $did = ($did === null) ? $scope . '_' . $action : $did;

        $ok = true;
        foreach ($targets as $aiid) {
            $ok = $this->sendAction(json_encode(array(
                'did' => $did, 'siid' => 8, 'aiid' => $aiid,
                'in' => array(array('piid' => 5, 'value' => ($scope == 'all') ? 1 : 0)),
            ))) && $ok;
        }
        return $ok;
    }
}
