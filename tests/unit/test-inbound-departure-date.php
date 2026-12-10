<?php
/**
 * Юнит-тест разбора даты отправления из параметра speach (Lib/InboundDepartureDate).
 *
 * Запуск локально или на PBX: php -f tests/unit/test-inbound-departure-date.php
 */

require_once __DIR__ . '/../lib/TestRunner.php';
require_once __DIR__ . '/../../Lib/InboundDepartureDate.php';

use Modules\ModuleAutoDialer\Lib\InboundDepartureDate;

$runner = new TestRunner('Inbound Departure Date');

$runner->run('Parses the 1C DDT form', function (): void {
    assertEq(['y' => 2026, 'm' => 12, 'd' => 9], InboundDepartureDate::parse('9 декабря 2026 г. 20:55:00'), 'day without leading zero');
    assertEq(['y' => 2026, 'm' => 12, 'd' => 15], InboundDepartureDate::parse('15 декабря 2026 г. 18:33:00'), 'two-digit day');
    assertEq(['y' => 2026, 'm' => 5, 'd' => 1], InboundDepartureDate::parse('1 мая 2026 г. 6:05:00'), 'May');
});

$runner->run('Parses numeric and English forms', function (): void {
    assertEq(['y' => 2026, 'm' => 12, 'd' => 9], InboundDepartureDate::parse('09.12.2026 14:30:00'), 'numeric date and time');
    assertEq(['y' => 2026, 'm' => 12, 'd' => 9], InboundDepartureDate::parse('09.12.2026'), 'numeric date');
    assertEq(['y' => 2026, 'm' => 12, 'd' => 9], InboundDepartureDate::parse('9 December 2026 20:55'), 'English month');
});

$runner->run('Rejects unknown values', function (): void {
    assertEq(null, InboundDepartureDate::parse(''), 'empty');
    assertEq(null, InboundDepartureDate::parse('завтра'), 'no date');
    assertEq(null, InboundDepartureDate::parse('32 декабря 2026 г.'), 'invalid day');
    assertEq(null, InboundDepartureDate::parse('9 декабрь 2026 г.'), 'unknown month');
});

$runner->run('Compares with today in the given timezone', function (): void {
    $months = [1 => 'января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $today = $now->format('j ') . $months[(int)$now->format('n')] . $now->format(' Y') . ' г. 12:00:00';
    $next = $now->modify('+1 day');
    $tomorrow = $next->format('j ') . $months[(int)$next->format('n')] . $next->format(' Y') . ' г. 12:00:00';
    assertTrue(InboundDepartureDate::isToday($today, 'UTC'), 'today matches');
    assertFalse(InboundDepartureDate::isToday($tomorrow, 'UTC'), 'tomorrow does not match');
    assertFalse(InboundDepartureDate::isToday('', 'UTC'), 'empty value does not match');
});

exit($runner->exitCode());
