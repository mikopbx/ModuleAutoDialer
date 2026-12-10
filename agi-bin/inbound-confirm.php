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
 * Если абонент положил трубку, пока подбиралась задача, строка закрывается как при отбойке
 * во время опроса — зависшая строка иначе исключила бы номер из обзвона.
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
    $linkedId = (string)$agi->get_variable('CHANNEL(linkedid)', true);
    $callId   = (string)$agi->get_variable('CHANNEL(callid)', true);
    if (empty($pollingIds)) {
        // Без списка опросов сценарий не запускаем: иначе выполнится любая задача номера.
        Util::sysLogMsg($syslogTag, 'Не задан аргумент polling=<id опроса>; вызов оставлен стандартному маршруту');
        exit(0);
    }
    $phone = preg_replace('/\D/', '', (string)($agi->request['agi_callerid'] ?? ''));
    if (strlen((string)$phone) < 5) {
        // Анонимный или служебный вызов.
        Util::sysLogMsg($syslogTag, 'Номер звонящего пуст или короче 5 цифр («' . $phone . '»), опрос не запускается; linkedId=' . $linkedId, LOG_WARNING);
        exit(0);
    }
    if (!empty($agi->get_variable('M_TASK_ID', true))) {
        // Вызов уже относится к обзвону.
        Util::sysLogMsg($syslogTag, 'Вызов уже относится к обзвону (M_TASK_ID задан), пропуск; linkedId=' . $linkedId, LOG_WARNING);
        exit(0);
    }
    $phoneId  = ConnectorDB::getPhoneIndex($phone);
    $context  = ConnectorDB::invoke('startInboundPolling', [$phoneId, $phone, $linkedId, $callId, $pollingIds], true, 15);
    if (empty($context['taskId'])) {
        if (empty($context)) {
            // invoke() вернул пустой ответ: воркер не ответил за таймаут.
            $reason = 'нет ответа ConnectorDB (таймаут?)';
            $level  = LOG_WARNING;
        } else {
            $reason = (string)($context['reason'] ?? '');
            if ($reason === '') {
                $reason = 'причина не указана';
            }
            $level  = LOG_WARNING;
        }
        Util::sysLogMsg($syslogTag, 'Номер ' . $phoneId . ': опрос не запущен (' . $reason . '); linkedId=' . $linkedId, $level);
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
    $handlerPushed = (string)($agi->set_variable('CHANNEL(hangup_handler_push)', 'dialer-inbound-hangup,s,1')['code'] ?? '') === '200';
    if (!$handlerPushed) {
        // Абонент положил трубку, пока выполнялся запрос к ConnectorDB: строка уже захвачена,
        // а обработчик отбойки на повешенный канал не встаёт. Закрываем строку сами, иначе
        // номер останется в InboundPolling и обзвон по нему не состоится.
        Util::sysLogMsg($syslogTag, 'Номер ' . $phoneId . ': вызов завершён до начала опроса, строка задачи ' . $context['taskId'] . ' закрывается; linkedId=' . $linkedId);
        ConnectorDB::invoke(ConnectorDB::FUNC_SAVE_STATE, [ConnectorDB::EVENT_END_CALL, $phone, (string)$context['taskId'], [
            'ID'         => $linkedId,
            'CALL_ID'    => $callId,
            'TIME'       => time(),
            'INBOUND'    => '1',
            'TECH_CAUSE' => '',
            'ATS_CAUSE'  => '',
        ]], false);
        exit(0);
    }
    Util::sysLogMsg($syslogTag, 'Номер ' . $phoneId . ': задача ' . $context['taskId'] . ', опрос ' . $context['pollingId'] . '; linkedId=' . $linkedId, LOG_WARNING);
    $agi->exec('Goto', 'dialer-polling,' . $context['pollingId'] . ',1');
} catch (\Throwable $e) {
    Util::sysLogMsg($syslogTag, 'Ошибка: ' . $e->getMessage() . ' в ' . $e->getFile() . ':' . $e->getLine(), LOG_ERR);
}
