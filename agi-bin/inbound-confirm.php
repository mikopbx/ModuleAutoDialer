#!/usr/bin/php
<?php
/*
 * MikoPBX - free phone system for small business
 * Copyright © 2017-2024 Alexey Portnov and Nikolay Beketov
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along with
 * this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * Входящий вызов пассажира: досрочное выполнение задачи обзвона по этому номеру.
 *
 * Подключается вручную в подконтексте провайдера (MikoPBX вызывает его через GosubIf):
 *   [<контекст провайдера>-custom]
 *   exten => _X!,1,AGI(<каталог модуля>/agi-bin/inbound-confirm.php, polling=<id опроса>)
 *    same => n,return
 *
 * Аргументы:
 *   polling=<id[,id...]> — опросы, задачи которых считаются бронью (обязательный);
 *   returnmode=gosub|goto — способ возврата в стандартный маршрут (по умолчанию gosub).
 *
 * Если подходящей задачи нет, скрипт ничего не делает, и вызов идёт по маршруту дальше.
 */

use MikoPBX\Core\Asterisk\AGI;
use MikoPBX\Core\System\Util;
use Modules\ModuleAutoDialer\bin\ConnectorDB;
require_once 'Globals.php';

$syslogTag = 'inbound-confirm';

/**
 * Разбирает аргументы AGI вида key=value.
 * @param array $argv
 * @return array
 */
function inboundConfirmArgs(array $argv): array
{
    $result = [];
    foreach (array_slice($argv, 1) as $arg) {
        $parts = explode('=', (string)$arg, 2);
        if (count($parts) === 2) {
            $result[trim($parts[0])] = trim($parts[1]);
        }
    }

    return $result;
}

try {
    $args = inboundConfirmArgs($argv ?? []);
    $pollingIds = array_values(array_filter(array_map('trim', explode(',', (string)($args['polling'] ?? ''))), 'strlen'));
    $agi = new AGI();
    if (empty($pollingIds)) {
        // Без списка опросов сценарий не запускаем: иначе выполнится любая задача номера.
        Util::sysLogMsg($syslogTag, 'Не задан аргумент polling=<id опроса>; вызов оставлен стандартному маршруту');
        exit(0);
    }
    $phone = preg_replace('/\D/', '', (string)($agi->request['agi_callerid'] ?? ''));
    if (strlen((string)$phone) < 5) {
        // Анонимный или служебный вызов.
        exit(0);
    }
    if (!empty($agi->get_variable('M_TASK_ID', true))) {
        // Вызов уже относится к обзвону.
        exit(0);
    }
    $phoneId  = ConnectorDB::getPhoneIndex($phone);
    $linkedId = (string)$agi->get_variable('CHANNEL(linkedid)', true);
    $callId   = (string)$agi->get_variable('CHANNEL(callid)', true);
    $context  = ConnectorDB::invoke('startInboundPolling', [$phoneId, $phone, $linkedId, $callId, $pollingIds], true, 15);
    if (empty($context['taskId'])) {
        Util::sysLogMsg($syslogTag, 'Номер ' . $phoneId . ': опрос не запущен (' . ($context['reason'] ?? 'no answer') . ')');
        exit(0);
    }
    $agi->set_variable('M_TASK_ID', (string)$context['taskId']);
    $agi->set_variable('M_OUT_NUMBER', (string)$phone);
    if (!empty($context['params'])) {
        $agi->set_variable('M_PARAMS', base64_encode($context['params']));
    }
    $agi->set_variable('M_INBOUND', '1');
    $agi->set_variable('M_INBOUND_RET_MODE', ($args['returnmode'] ?? 'gosub') === 'goto' ? 'goto' : 'gosub');
    // Адрес возврата для режима goto.
    $agi->set_variable('M_INBOUND_RET_CTX', (string)($agi->request['agi_context'] ?? ''));
    $agi->set_variable('M_INBOUND_RET_EXTEN', (string)($agi->request['agi_extension'] ?? ''));
    $agi->set_variable('M_INBOUND_RET_PRI', (string)((int)($agi->request['agi_priority'] ?? 0) + 1));
    $agi->set_variable('CHANNEL(hangup_handler_push)', 'dialer-inbound-hangup,s,1');
    Util::sysLogMsg($syslogTag, 'Номер ' . $phoneId . ': задача ' . $context['taskId'] . ', опрос ' . $context['pollingId']);
    $agi->exec('Goto', 'dialer-polling,' . $context['pollingId'] . ',1');
} catch (\Throwable $e) {
    Util::sysLogMsg($syslogTag, 'Ошибка: ' . $e->getMessage());
}
