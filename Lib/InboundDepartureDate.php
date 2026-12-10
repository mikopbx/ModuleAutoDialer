<?php

namespace Modules\ModuleAutoDialer\Lib;

use MikoPBX\Common\Models\PbxSettings;

/**
 * Дата отправления из параметра speach строки задачи.
 * 1С передаёт Формат(ВремяОтправления, "ДЛФ=DDT"): "9 декабря 2026 г. 20:55:00".
 */
class InboundDepartureDate
{
    /** Названия месяцев в родительном падеже (1С, русский язык). */
    private const MONTHS_RU = [
        'января'   => 1,
        'февраля'  => 2,
        'марта'    => 3,
        'апреля'   => 4,
        'мая'      => 5,
        'июня'     => 6,
        'июля'     => 7,
        'августа'  => 8,
        'сентября' => 9,
        'октября'  => 10,
        'ноября'   => 11,
        'декабря'  => 12,
    ];

    /** Запасной вариант — английские названия. */
    private const MONTHS_EN = [
        'january'   => 1,
        'february'  => 2,
        'march'     => 3,
        'april'     => 4,
        'may'       => 5,
        'june'      => 6,
        'july'      => 7,
        'august'    => 8,
        'september' => 9,
        'october'   => 10,
        'november'  => 11,
        'december'  => 12,
    ];

    /**
     * Возвращает ['y' => год, 'm' => месяц, 'd' => день] или null, если дата не распознана.
     *
     * @param string $speach
     *
     * @return array|null
     */
    public static function parse(string $speach): ?array
    {
        $speach = trim(str_replace("\xC2\xA0", ' ', $speach));
        $day = 0;
        $month = 0;
        $year = 0;
        if (preg_match('/(\d{1,2})\.(\d{1,2})\.(\d{4})/u', $speach, $m) === 1) {
            // 09.12.2026 14:30:00
            $day = (int)$m[1];
            $month = (int)$m[2];
            $year = (int)$m[3];
        } elseif (preg_match('/(\d{1,2})\s+([A-Za-zА-Яа-яЁё]+)\s+(\d{4})/u', $speach, $m) === 1) {
            // 9 декабря 2026 г. 20:55:00
            $day = (int)$m[1];
            $name = mb_strtolower($m[2], 'UTF-8');
            $month = self::MONTHS_RU[$name] ?? self::MONTHS_EN[$name] ?? 0;
            $year = (int)$m[3];
        }
        if ($month === 0 || !checkdate($month, $day, $year)) {
            return null;
        }

        return ['y' => $year, 'm' => $month, 'd' => $day];
    }

    /**
     * Дата отправления совпадает с текущей датой в заданном поясе.
     * Пустой $timeZone — пояс АТС.
     *
     * @param string $speach
     * @param string $timeZone
     *
     * @return bool
     */
    public static function isToday(string $speach, string $timeZone = ''): bool
    {
        $date = self::parse($speach);
        if ($date === null) {
            return false;
        }
        if ($timeZone === '') {
            $timeZone = (string)PbxSettings::getValueByKey('PBXTimezone');
        }
        if ($timeZone === '') {
            $timeZone = date_default_timezone_get();
        }
        $now = new \DateTimeImmutable('now', new \DateTimeZone($timeZone));

        return (int)$now->format('Y') === $date['y']
            && (int)$now->format('n') === $date['m']
            && (int)$now->format('j') === $date['d'];
    }
}
