<?php
/*
 * MikoPBX - free phone system for small business
 * Copyright © 2017-2023 Alexey Portnov and Nikolay Beketov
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
 * You should have received a copy of the GNU General Public License along with this program.
 * If not, see <https://www.gnu.org/licenses/>.
 */

namespace Modules\ModuleAutoDialer\bin;

use MikoPBX\Common\Models\PbxSettings;
use MikoPBX\Core\System\PBX;
use MikoPBX\Core\System\Util;
use MikoPBX\Core\Workers\WorkerBase;
use MikoPBX\Core\System\BeanstalkClient;
use MikoPBX\PBXCoreREST\Lib\PBXApiResult;
use Modules\ModuleAutoDialer\Lib\AutoDialerMain;
use Modules\ModuleAutoDialer\Lib\DialingCandidateSelector;
use Modules\ModuleAutoDialer\Lib\DialingWindow;
use Modules\ModuleAutoDialer\Lib\InboundDepartureDate;
use Modules\ModuleAutoDialer\Lib\YandexRecognize;
use Modules\ModuleAutoDialer\Lib\Logger;
use Modules\ModuleAutoDialer\Lib\MikoPBXVersion;
use Modules\ModuleAutoDialer\Models\AudioFiles;
use Modules\ModuleAutoDialer\Models\Clients;
use Modules\ModuleAutoDialer\Models\ClientsPhones;
use Modules\ModuleAutoDialer\Models\ClientsProperties;
use Modules\ModuleAutoDialer\Models\ModuleAutoDialer;
use Modules\ModuleAutoDialer\Models\PolingResults;
use Modules\ModuleAutoDialer\Models\Polling;
use Modules\ModuleAutoDialer\Models\Question;
use Modules\ModuleAutoDialer\Models\QuestionActions;
use Modules\ModuleAutoDialer\Models\TaskResults;
use Modules\ModuleAutoDialer\Models\Tasks;
use Exception;

require_once 'Globals.php';

class ConnectorDB extends WorkerBase
{
    public const FUNC_SAVE_STATE                    = 'saveStateData';

    public const EVENT_CREATE_TASK                  = 'CreateTask';
    public const EVENT_CREATE_CALL_FILE             = 'CreateCallFile';
    public const EVENT_AFTER_DIAL_OUT               = 'afterDialOut';
    public const EVENT_FAIL_ORIGINATE               = 'failedOriginate';
    public const EVENT_START_DIAL_IN                = 'startDial';
    public const EVENT_END_DIAL_IN                  = 'endDial';
    public const EVENT_END_CALL                     = 'endCall';
    public const EVENT_POLLING                      = 'EVENT_POLLING';
    public const EVENT_POLLING_END                  = 'EVENT_POLLING_END';
    public const EVENT_ALL_USER_BUSY                = 'allUserBusy';
    public const EVENT_USER_CANCEL_CALLBACK         = 'UserCancelCallback';
    // Строка номера захвачена входящим вызовом (agi-bin/inbound-confirm.php).
    public const EVENT_INBOUND_POLLING               = 'InboundPolling';
    public const RESULT_SUCCESS                     = 'SUCCESS';
    public const RESULT_SUCCESS_ANOTHER_PHONE       = 'SUCCESS_ANOTHER_PHONE';
    public const RESULT_SUCCESS_EXTERNAL_SIGNAL     = 'SUCCESS_EXTERNAL_SIGNAL';
    public const RESULT_SUCCESS_CLIENT_H            = 'SUCCESS_CLIENT_H';
    public const RESULT_SUCCESS_USER_H              = 'SUCCESS_USER_H';
    public const RESULT_SUCCESS_POLLING             = 'SUCCESS_POLLING';
    public const RESULT_FAIL                        = 'FAIL';
    public const RESULT_FAIL_CLIENT_H_BEFORE_ANSWER = 'FAIL_CLIENT_H_BEFORE_ANSWER';
    public const RESULT_FAIL_USER_H_BEFORE_ANSWER   = 'FAIL_USER_H_BEFORE_CLIENT_ANSWER';
    public const RESULT_FAIL_USER_NO_ANSWER         = 'FAIL_USER_NO_ANSWER';
    public const RESULT_FAIL_USER_BUSY              = 'FAIL_USER_BUSY';
    public const RESULT_FAIL_ROUTE                  = 'FAIL_ROUTE';
    public const RESULT_FAIL_PROVIDER               = 'FAIL_PROVIDER';
    public const RESULT_FAIL_POLLING                = 'FAIL_POLLING';

    private const BATCH_INSERT_SIZE = 100;
    // Метка в params: номер исключён из задачи внешней системой, строка хранится как история обзвона.
    private const PARAM_REMOVED = '__removed';

    private Logger $logger;
    /** @var \Phalcon\Db\Adapter\AdapterInterface Соединение с БД модуля */
    private $moduleDb;

    /**
     * Handles the received signal.
     *
     * @param int $signal The signal to handle.
     *
     * @return void
     */
    public function signalHandler(int $signal): void
    {
        parent::signalHandler($signal);
        $title = cli_get_process_title();
        if (strncmp($title, 'SHUTDOWN_', 9) !== 0) {
            cli_set_process_title('SHUTDOWN_' . $title);
        }
    }

    /**
     * Starts the listener worker.
     *
     * @param $argv
     */
    public function start($argv):void
    {
        $task = Tasks::findFirst();
        if(!$task){
            $task = new Tasks();
            $task->id = 1000000000;
            $task->name = 'demo';
            $task->state=1;
            $task->save();
            $task->delete();
        }
        $this->moduleDb = (new TaskResults())->getWriteConnection();
        $this->logger   = new Logger('ConnectorDB', 'ModuleAutoDialer');
        $this->logger->writeInfo('Starting...');
        $beanstalk      = new BeanstalkClient(self::class);
        $beanstalk->subscribe(self::class, [$this, 'onEvents']);
        $beanstalk->subscribe($this->makePingTubeName(self::class), [$this, 'pingCallBack']);
        while ($this->needRestart === false) {
            $beanstalk->wait();
            $this->logger->rotate();
        }
    }

    public function pingCallBack(BeanstalkClient $message): void
    {
        parent::pingCallBack($message);
    }

    /**
     * Handles incoming IPC requests via Beanstalk.
     * @param $tube
     * @return void
     */
    private const ALLOWED_IPC_METHODS = [
        'saveStateData', 'savePolingResult', 'saveAudioFile', 'listAudioFiles', 'deleteAudioFile',
        'getSliceTask', 'deleteTask', 'addClient', 'deleteClient', 'findClientByPhone',
        'addPolling', 'deletePolling', 'addQuestion', 'changeTask', 'getTask', 'getTasks',
        'addTask', 'taskSignalClose', 'getResults', 'getResultsPolling',
        'getPolling', 'getPollingById', 'startInboundPolling',
        'recognizeAudio', 'getRecognizedResults', 'getResultsPollingByLinkedId',
    ];

    public function onEvents($tube): void
    {
        $data = [];
        try {
            $pathToData = $tube->getBody();
            if(file_exists($pathToData)) {
                $data = json_decode(file_get_contents($pathToData), true, 512, JSON_THROW_ON_ERROR);
                unlink($pathToData);
            }
        }catch (Exception $e){
            return;
        }
        $action = $data['action']??'';
        if($action === 'invoke'){
            $res_data = [];
            $funcName = $data['function']??'';
            if(in_array($funcName, self::ALLOWED_IPC_METHODS, true) && method_exists($this, $funcName)){
                try {
                    if(count($data['args']) === 0){
                        $res_data = $this->$funcName();
                    }else{
                        $res_data = $this->$funcName(...$data['args']??[]);
                    }
                } catch (\Throwable $e) {
                    // Исключение между begin() и commit() оставляет транзакцию открытой: соединение
                    // держит RESERVED-lock SQLite и замораживает запись в БД для всех процессов.
                    $this->rollBackLeakedTransaction($funcName);
                    $this->logger->writeError(['action' => __FUNCTION__, 'function' => $funcName, 'error' => $e->getMessage(), 'file' => $e->getFile() . ':' . $e->getLine()]);
                    $res_data = ['error' => $e->getMessage(), 'function' => $funcName];
                }
            }
            if ($res_data instanceof PBXApiResult) {
                $res_data = $res_data->getResult();
            }
            if(isset($data['need-ret'])){
                $tube->reply(serialize($res_data));
            }
        }
    }

    /**
     * Открывает транзакцию. Если предыдущая осталась открытой (исключение между begin() и commit()),
     * сначала откатывает её: иначе begin() падает с «There is already an active transaction», а соединение
     * держит RESERVED-lock SQLite, замораживая запись в БД для всех процессов.
     * @return void
     */
    private function beginTransaction(): void
    {
        if ($this->moduleDb !== null && $this->moduleDb->isUnderTransaction()) {
            $this->rollBackLeakedTransaction('beginTransaction');
        }
        $this->moduleDb->begin();
    }

    /**
     * Откатывает оставленную открытой транзакцию — страховка от «замороженной» БД.
     * @param string $context
     * @return void
     */
    private function rollBackLeakedTransaction(string $context): void
    {
        if ($this->moduleDb === null || !$this->moduleDb->isUnderTransaction()) {
            return;
        }
        try {
            $this->moduleDb->rollback();
            $this->logger->writeError(['action' => __FUNCTION__, 'context' => $context, 'state' => 'Rolled back a leaked open transaction']);
        } catch (\Throwable $e) {
            $this->logger->writeError(['action' => __FUNCTION__, 'context' => $context, 'error' => 'Rollback failed: ' . $e->getMessage()]);
        }
    }

    /**
     * Saves a polling result.
     * @param $data
     * @return bool
     */
    public function savePolingResult($data):bool
    {
        $result = new PolingResults();
        foreach ($result->toArray() as $key => $oldValue){
            if('id' === $key){
                continue;
            }
            $value = $data[$key]??$oldValue;
            $result->writeAttribute($key, $value);
        }
        $result->changeTime = microtime(true);
        $resSave = $result->save();
        if(!$resSave){
            $this->logger->writeInfo(['action' => __FUNCTION__, 'error-save' => $data]);
            return false;
        }
        // Если запрошено распознавание — запускаем STT
        $needRecognize = $data['needRecognize'] ?? '';
        if ($needRecognize === '1' && !empty($data['exten'])) {
            $this->recognizeAudio([
                'pollingResultId' => $result->id,
                'wavFile'         => $data['exten'],
                'lang'            => $data['lang'] ?? 'ru-RU',
            ]);
        }
        return true;
    }

    /**
     * Распознаёт аудиофайл через Yandex STT и сохраняет результат в PolingResults.
     * @param array $data — ['pollingResultId' => int, 'wavFile' => string, 'lang' => string]
     * @return bool
     */
    public function recognizeAudio(array $data): bool
    {
        $resultId = $data['pollingResultId'] ?? 0;
        $wavFile  = $data['wavFile'] ?? '';
        $lang     = $data['lang'] ?? 'ru-RU';

        /** @var ModuleAutoDialer $settings */
        $settings = ModuleAutoDialer::findFirst();
        if (!$settings || empty($settings->yandexApiKey) || empty($settings->yandexFolderId)) {
            $this->logger->writeError(['action' => __FUNCTION__, 'error' => 'STT settings missing (yandexApiKey or yandexFolderId)']);
            return false;
        }
        $recognizer = new YandexRecognize($settings->yandexApiKey, $settings->yandexFolderId);
        $text = $recognizer->recognizeFile($wavFile, $lang);
        if ($text === null) {
            $this->logger->writeInfo(['action' => __FUNCTION__, 'info' => 'STT returned null', 'file' => $wavFile]);
            return false;
        }
        $polResult = PolingResults::findFirst((int)$resultId);
        if ($polResult) {
            $polResult->recognizedText = $text;
            $polResult->changeTime = microtime(true);
            $polResult->save();
            $this->logger->writeInfo(['action' => __FUNCTION__, 'id' => $resultId, 'text' => $text]);
        }
        return true;
    }

    /**
     * Возвращает STT-результаты для текущего звонка.
     * @param string $linkedId
     * @return array
     */
    public function getRecognizedResults(string $linkedId): array
    {
        $res = new PBXApiResult();
        $res->success = true;
        // Ищем записи с непустым recognizeLabel (вопросы с STT/DTMF-вводом)
        $results = PolingResults::find([
            'conditions' => 'linkedId = :linkedId: AND recognizeLabel != :empty:',
            'bind' => ['linkedId' => $linkedId, 'empty' => ''],
            'order' => 'id ASC',
        ]);
        // Берём только последний результат по каждому questionCrmId
        $latest = [];
        foreach ($results as $r) {
            // Используем recognizedText (STT), а если пуст — result (DTMF-ввод из Read) как fallback
            $text = !empty($r->recognizedText) ? $r->recognizedText : $r->result;
            if (empty($text) || $text === '-') {
                continue;
            }
            $latest[$r->questionCrmId] = [
                'questionCrmId'  => $r->questionCrmId,
                'recognizedText' => $text,
                'recognizeLabel' => $r->recognizeLabel,
            ];
        }
        $res->data = array_values($latest);
        return $res->getResult();
    }

    /**
     * Возвращает все результаты опроса по linkedId (для отправки в CRM).
     * @param string $linkedId
     * @return array
     */
    public function getResultsPollingByLinkedId(string $linkedId): array
    {
        $res = new PBXApiResult();
        $res->success = true;
        $results = PolingResults::find([
            'conditions' => 'linkedId = :linkedId:',
            'bind' => ['linkedId' => $linkedId],
            'order' => 'id ASC',
        ]);
        $data = [];
        foreach ($results as $r) {
            $data[] = [
                'questionCrmId'  => $r->questionCrmId,
                'pollingId'      => $r->pollingId,
                'result'         => $r->result,
                'exten'          => $r->exten,
                'recognizedText' => $r->recognizedText,
                'recognizeLabel' => $r->recognizeLabel,
                'phone'          => $r->phone,
            ];
        }
        $res->data = $data;
        return $res->getResult();
    }

    /**
     * Saves an uploaded audio file.
     * @param $path
     * @param $name
     * @return PBXApiResult
     */
    public function saveAudioFile($path, $name):PBXApiResult
    {
        $result = new PBXApiResult();

        $modulesDir     = $this->di->getShared('config')->path('core.modulesDir');
        $audioDir       = $modulesDir."/ModuleAutoDialer/db/audio";
        Util::mwMkdir($audioDir);
        $newPath        = $audioDir."/".basename($path);
        $fileDbRecord = AudioFiles::findFirst(['name = :name:', 'bind' => ['name' => $name]]);
        if($fileDbRecord){
            $newPath = $fileDbRecord->path;
        }
        copy($path,$newPath);
        unlink($path);

        $res = AutoDialerMain::convertAudioFileAction($newPath);
        $resFile = $res->data[0]??'';
        if($res->success && file_exists($resFile)){
            // Audio conversion successful.
            $result->data['filename'] = $newPath;
            $result->success = true;
            if(!$fileDbRecord){
                $fileDbRecord  = new AudioFiles();
                $fileDbRecord->path = $newPath;
                $fileDbRecord->name = $name;
                $result->success = $fileDbRecord->save();
            }
        }else{
            unlink($newPath);
        }
        return $result;
    }

    /**
     * Returns list of audio files.
     * @return PBXApiResult
     */
    public function listAudioFiles():PBXApiResult
    {
        $result = new PBXApiResult();
        $result->data = AudioFiles::find()->toArray();
        $result->success = true;

        return $result;
    }

    /**
     * Deletes an audio file.
     * @param $name
     * @return PBXApiResult
     */
    public function deleteAudioFile($name):PBXApiResult{

        $result = new PBXApiResult();
        $data = AudioFiles::findFirst(['name=:name:', 'bind' => ['name' => $name]]);
        $result->success = true;
        if($data){
            shell_exec(Util::which('rm')." -rf ".Util::trimExtensionForFile($data->path).'.*');
            $result->success = $data->delete();
        }
        return $result;
    }

    /**
     * Updates the task result state for a phone number.
     * @param $state
     * @param $outNum
     * @param $taskId
     * @param $data
     * @return bool
     */
    public function saveStateData($state, $outNum, $taskId, $data):bool
    {
        $phoneId = self::getPhoneIndex($outNum);
        if(empty($taskId)){
            $this->logger->writeError(['action' => __FUNCTION__, 'state' => 'Fail update state', 'outNum' => $outNum, 'taskId' => $taskId, 'data' => $data]);
            return false;
        }
        // При retry несколько строк с одним taskId+phoneId (разные попытки).
        // Сортировка closeTime ASC гарантирует, что открытая строка (closeTime=0) будет первой.
        $taskRow = TaskResults::findFirst([
            'taskId = :taskId: AND phoneId = :phoneId:',
            'bind' => ['taskId' => $taskId, 'phoneId' => $phoneId],
            'order' => 'closeTime ASC, id DESC'
        ]);
        if(!$taskRow ){
            $taskRow = new TaskResults();
            $taskRow->taskId        = $taskId;
            $taskRow->phoneId       = $phoneId;
        }elseif (!empty($taskRow->result) || (int)$taskRow->closeTime !== 0) {
            $this->logger->writeInfo(['Modification is prohibited. The task is closed.']);
            return true;
        }
        // Строка в состоянии CreateTask ещё не обзванивалась. Принимаем только EVENT_CREATE_CALL_FILE.
        // Остальные события — от предыдущей попытки (hangup handler и т.д.), игнорируем.
        if($taskRow->state === self::EVENT_CREATE_TASK && self::EVENT_CREATE_CALL_FILE !== $state) {
            $this->logger->writeInfo(['Ignoring event for CreateTask row (belongs to previous attempt)', 'state' => $state, 'taskId' => $taskId]);
            return true;
        }
        // Строка захвачена входящим вызовом (agi-bin/inbound-confirm.php).
        $inboundEvent = ($data['INBOUND'] ?? '') === '1';
        $isInboundRow = $taskRow->state === self::EVENT_INBOUND_POLLING;
        if($isInboundRow && !$inboundEvent){
            // Событие относится к параллельному исходящему вызову — игнорируем.
            $this->logger->writeInfo(['action' => __FUNCTION__, 'state' => 'Ignore outbound event for inbound row', 'event' => $state, 'taskId' => $taskId]);
            return true;
        }
        $taskRow->changeTime = microtime(true);
        if(isset($data['CALL_ID'])){
            $taskRow->verboseCallId = $data['CALL_ID'];
            $taskRow->linkedId      = $data['ID'];
        }
        if(self::EVENT_CREATE_CALL_FILE === $state){
            $taskRow->state = $state;
            $taskRow->callFile = $data['filename'];
        }elseif(self::EVENT_AFTER_DIAL_OUT === $state){
            $taskRow->state = $state;
            // Event after Dial to the external phone number.
            $taskRow->outDialState = $data['DIALSTATUS'];
        }elseif(self::EVENT_POLLING_END === $state){
            $taskRow->state = $state;
            $taskRow->result = self::RESULT_SUCCESS_POLLING;
        }elseif(self::EVENT_POLLING === $state){
            if(!$isInboundRow){
                // Для строки входящего вызова сохраняем состояние InboundPolling.
                $taskRow->state = $state;
            }
        }elseif(self::EVENT_ALL_USER_BUSY === $state || self::EVENT_USER_CANCEL_CALLBACK === $state){
            $taskRow->state = $state;
            $taskRow->result = self::RESULT_FAIL_USER_BUSY;
        }elseif(self::EVENT_END_CALL === $state){
            if($isInboundRow){
                // Входящий вызов завершился до конца опроса. Пассажир на связи — считаем дозвон.
                $taskRow->result = self::RESULT_SUCCESS_POLLING;
            }elseif($taskRow->state === self::EVENT_POLLING){
                $taskRow->result = self::RESULT_FAIL_POLLING;
            }elseif ($data['DIALSTATUS'] === 'ANSWER'){
                if($data['IS_CALLBACK'] === '1'){
                    $taskRow->result = self::RESULT_SUCCESS;
                }elseif($taskRow->state === self::EVENT_START_DIAL_IN){
                    $taskRow->result = self::RESULT_SUCCESS_CLIENT_H;
                }elseif($taskRow->state === self::EVENT_END_DIAL_IN){
                    $taskRow->result = self::RESULT_SUCCESS_USER_H;
                }else{
                    $taskRow->result = self::RESULT_SUCCESS;
                }
            }elseif($taskRow->state === self::EVENT_START_DIAL_IN){
                // Call ended BEFORE the employee answered.
                $taskRow->result = ($data['IS_CALLBACK'] !== '1')?
                                        self::RESULT_FAIL_CLIENT_H_BEFORE_ANSWER:
                                        self::RESULT_FAIL_USER_H_BEFORE_ANSWER;
            }
            // Fallback: если ни одно условие не установило result — звонок не состоялся.
            if(empty($taskRow->result)){
                $taskRow->result = self::RESULT_FAIL;
            }
            // Event on hangup of the external number channel.
            $taskRow->state = $state;
            $taskRow->cause = $data['TECH_CAUSE'];
        }elseif(self::EVENT_FAIL_ORIGINATE === $state){
            // Outbound call to external number failed.
            if(self::EVENT_CREATE_CALL_FILE  === $taskRow->state){
                // Route not found
                $taskRow->result = self::RESULT_FAIL_ROUTE;
            }elseif (self::EVENT_AFTER_DIAL_OUT === $taskRow->state && $taskRow->cause === null){
                $taskRow->result = self::RESULT_FAIL_PROVIDER;
            }
            $taskRow->state  = $state;
            if(empty($taskRow->result)){
                $taskRow->result = self::RESULT_FAIL;
            }
        }elseif (self::EVENT_START_DIAL_IN === $state){
            // Event before Dial to the internal extension.
            $taskRow->state = $state;
        }elseif(self::EVENT_END_DIAL_IN === $state){
            $taskRow->state = $state;
            // Event after Dial to the internal extension.
            $taskRow->inDialState = $data['DIALSTATUS'];
            if('ANSWER' !==  $data['DIALSTATUS']){
                $taskRow->result = self::RESULT_FAIL_USER_NO_ANSWER;
            }
        }

        if(!empty($taskRow->result)){
            $taskRow->closeTime = microtime(true);
        }
        for ($i = 1; $i <= 5; $i++) {
            $result = $taskRow->save();
            if (!$result){
                usleep(300000);
                continue;
            }
            break;
        }

        // Check whether to ignore the call result status.
        $attemptUntilSignal = (int)($data['ATTEMPT_UTIL_SIGNAL'] ?? 0);
        // Для строки входящего вызова новую попытку не создаём: пассажир уже на связи.
        // Номер исключён из задачи во время вызова — повторно не звоним.
        $allowRetry = !$isInboundRow && !$inboundEvent && !self::isRemovedRow($taskRow->params);
        if(!$result){
            $this->logger->writeError(['action' => __FUNCTION__, 'state' => 'Fail update state', 'outNum' => $outNum, 'taskId' => $taskId, 'data' => $data]);
        }elseif($allowRetry && (( ($attemptUntilSignal === 1 && !empty($taskRow->result)) || strpos($taskRow->result ?? '', self::RESULT_FAIL) === 0)
                &&  $taskRow->attemptNumber < (int)($data['MAX_ATTEMPT'] ?? 1))){
            $newTaskRow = new TaskResults();
            $keysForCopy = ['taskId', 'phoneId', 'clientId', 'phone', 'params'];
            foreach ($keysForCopy as $key) {
                $newTaskRow->$key  = $taskRow->$key;
            }
            $newTaskRow->attemptNumber = $taskRow->attemptNumber + 1;
            $newTaskRow->timeCallAllow = time() + (int)($data['TRY_INTERVAL'] ?? 60);
            $newTaskRow->changeTime = time();
            $newTaskRow->closeTime = 0;
            $newTaskRow->state = self::EVENT_CREATE_TASK;
            if($newTaskRow->save()){
                $this->logger->writeInfo(['action' => __FUNCTION__, 'state' => 'add new TaskResults', 'data' => $newTaskRow->toArray()]);
            }else{
                $this->logger->writeError(['action' => __FUNCTION__, 'state' => 'FAIL add new TaskResults', 'data' => $newTaskRow->toArray()]);
            }
        }elseif (strpos($taskRow->result ?? '', self::RESULT_SUCCESS) === 0 && !empty($taskRow->clientId)){
            // Stop calls to other phone numbers of this client.
            $this->closeClientOtherPhones($taskRow);
        }
        if($result && $isInboundRow && !empty($taskRow->result)){
            $this->finishInboundSiblings($taskRow);
        }
        return $result;
    }

    /**
     * Закрывает остальные открытые номера того же клиента в задаче строки (SUCCESS_ANOTHER_PHONE):
     * пассажир на связи, обзванивать другие его номера не нужно. Применяется и к основной строке,
     * и к строкам-сиблингам в других задачах.
     * @param TaskResults $taskRow закрытая строка с результатом SUCCESS*
     * @return void
     */
    private function closeClientOtherPhones(TaskResults $taskRow): void
    {
        if(strpos($taskRow->result ?? '', self::RESULT_SUCCESS) !== 0 || empty($taskRow->clientId)){
            return;
        }
        $clientsRows = TaskResults::find([
            'taskId = :taskId: AND clientId = :clientId: AND closeTime = 0 AND state = :state:',
            'bind' => [
                'taskId'   => $taskRow->taskId,
                'clientId' => $taskRow->clientId,
                'state'    => self::EVENT_CREATE_TASK,
            ]
        ]);
        foreach ($clientsRows as $clientRow){
            $clientRow->state      = self::RESULT_SUCCESS_ANOTHER_PHONE;
            $clientRow->result     = self::RESULT_SUCCESS_ANOTHER_PHONE;
            $clientRow->closeTime  = $taskRow->closeTime;
            $clientRow->changeTime = time();
            if(!$this->saveWithRetry($clientRow)){
                $this->logger->writeError(['action' => __FUNCTION__, 'state' => 'Fail close another phone of the client', 'taskId' => $clientRow->taskId, 'phoneId' => $clientRow->phoneId]);
            }
        }
    }

    /**
     * Закрывает строки этого же номера в остальных задачах, захваченных входящим вызовом,
     * и переносит ответы опроса под эти задачи. Ответы копируются и под задачу самой строки:
     * при восстановлении зависших строк первой может обрабатываться не та задача, под которой
     * записаны ответы.
     * @param TaskResults $taskRow
     * @return void
     */
    private function finishInboundSiblings(TaskResults $taskRow): void
    {
        if(empty($taskRow->linkedId)){
            return;
        }
        // Ответы вызова читаем один раз и материализуем: ниже в m_PolingResults добавляются
        // копии, и ленивый курсор по той же таблице мог бы их подхватить или потерять.
        $answers = PolingResults::find([
            'conditions' => 'phoneId = :phoneId: AND linkedId = :linkedId:',
            'bind' => ['phoneId' => $taskRow->phoneId, 'linkedId' => $taskRow->linkedId],
        ])->toArray();
        // Поиск по phoneId использует индекс; в состоянии InboundPolling у номера — строки одного вызова.
        $siblings = TaskResults::find([
            'conditions' => 'phoneId = :phoneId: AND state = :state: AND closeTime = 0 AND id <> :id:',
            'bind' => [
                'phoneId' => $taskRow->phoneId,
                'state'   => self::EVENT_INBOUND_POLLING,
                'id'      => $taskRow->id,
            ],
        ]);
        foreach ($siblings as $sibling){
            if($sibling->linkedId !== $taskRow->linkedId){
                continue;
            }
            // Сначала копии ответов, затем закрытие строки: если копирование не удалось, строка
            // остаётся открытой, и resetStuckInbound() повторит попытку (копирование идемпотентно).
            // Закрывать строку без ответов нельзя — потеря была бы невосстановима.
            if(!$this->copyInboundAnswers($answers, (int)$sibling->taskId)){
                $this->logger->writeError(['action' => __FUNCTION__, 'state' => 'Fail copy answers, sibling left open', 'taskId' => $sibling->taskId, 'phoneId' => $sibling->phoneId]);
                continue;
            }
            $sibling->state      = $taskRow->state;
            $sibling->result     = $taskRow->result;
            $sibling->closeTime  = $taskRow->closeTime;
            $sibling->changeTime = microtime(true);
            if(!$this->saveWithRetry($sibling)){
                // Без записи в журнале такая строка осталась бы InboundPolling незамеченной
                // до resetStuckInbound().
                $this->logger->writeError(['action' => __FUNCTION__, 'state' => 'Fail close inbound row of another task', 'taskId' => $sibling->taskId, 'phoneId' => $sibling->phoneId]);
                continue;
            }
            // Другие номера этого клиента в задаче-сиблинге тоже не обзваниваем.
            $this->closeClientOtherPhones($sibling);
        }
        $this->copyInboundAnswers($answers, (int)$taskRow->taskId);
    }

    /**
     * Копирует ответы опроса вызова под задачу, пропуская те, что уже ей принадлежат.
     * Идемпотентно: ответы различаются только id/taskId/changeTime, поэтому сигнатура без этих
     * полей совпадает у оригинала и его копий — повторное восстановление не плодит дубли.
     * @param array $answers строки m_PolingResults этого вызова (toArray)
     * @param int $taskId
     * @return bool удалось ли сохранить все копии (true, если копировать нечего)
     */
    private function copyInboundAnswers(array $answers, int $taskId): bool
    {
        $ok = true;
        $present = [];
        foreach ($answers as $answer){
            if((int)$answer['taskId'] === $taskId){
                $present[$this->inboundAnswerKey($answer)] = true;
            }
        }
        foreach ($answers as $answer){
            if((int)$answer['taskId'] === $taskId){
                continue;
            }
            $key = $this->inboundAnswerKey($answer);
            if(isset($present[$key])){
                continue;
            }
            $present[$key] = true;
            $copy = new PolingResults();
            foreach ($answer as $k => $value){
                if('id' === $k){
                    continue;
                }
                $copy->writeAttribute($k, $value);
            }
            $copy->taskId     = $taskId;
            $copy->changeTime = microtime(true);
            if(!$this->saveWithRetry($copy)){
                $ok = false;
                $this->logger->writeError(['action' => __FUNCTION__, 'state' => 'Fail copy inbound answer', 'taskId' => $taskId, 'phoneId' => $answer['phoneId'], 'answerId' => $answer['id']]);
            }
        }

        return $ok;
    }

    /**
     * Сигнатура ответа вызова без id/taskId/changeTime: оригинал и его копии дают одинаковый ключ.
     * @param array $answer
     * @return string
     */
    private function inboundAnswerKey(array $answer): string
    {
        $parts = [];
        foreach ($answer as $key => $value){
            if(in_array($key, ['id', 'taskId', 'changeTime'], true)){
                continue;
            }
            $parts[] = $key . '=' . (string)$value;
        }

        return implode('|', $parts);
    }

    /**
     * Сохраняет модель с несколькими попытками — так же, как основную строку задачи в saveStateData().
     * Ошибка БД (например, блокировка) приходит исключением, а не возвратом false, поэтому ловим
     * и то и другое; повтор имеет смысл только для временных ошибок.
     * @param \Phalcon\Mvc\ModelInterface $model
     * @return bool
     */
    private function saveWithRetry($model): bool
    {
        $result = false;
        $error  = '';
        for ($i = 1; $i <= 5; $i++) {
            try {
                $result = $model->save();
            } catch (\Throwable $e) {
                $result = false;
                $error  = $e->getMessage();
            }
            if ($result) {
                break;
            }
            if ($i < 5) {
                usleep(300000);
            }
        }
        if (!$result) {
            $this->logger->writeError(['action' => __FUNCTION__, 'state' => 'Fail save model', 'model' => get_class($model), 'error' => $error]);
        }

        return $result;
    }

    /**
     * Invokes a method on the worker running in a separate process via Beanstalk IPC.
     * @param string $function Method name to call on the worker
     * @param array $args Arguments to pass to the method
     * @param bool $retVal Whether to wait for a return value
     * @param int $timeout Request timeout in seconds
     * @return array|bool|mixed
     */
    public static function invoke(string $function, array $args = [], bool $retVal = true, int $timeout = 20){
        $req = [
            'action'   => 'invoke',
            'function' => $function,
            'args'     => $args
        ];
        $client = new BeanstalkClient(self::class);
        try {
            if($retVal){
                $req['need-ret'] = true;
                $pathToData = self::saveInTmpFile($req);
                $result = $client->request($pathToData, $timeout);
            }else{
                $pathToData = self::saveInTmpFile($req);
                $client->publish($pathToData);
                return true;
            }
            $object = unserialize($result, ['allowed_classes' => [PBXApiResult::class]]);
            if(!is_array($object)){
                $object = [];
            }
            if(is_array($object)){
                $results = $object['data']['results']??'';
                if(file_exists($results)){
                    $object['data']['results'] = json_decode(file_get_contents($object['data']['results']), true);
                }
                $results = $object['data']['resultsPoling']??'';
                if(file_exists($results)){
                    $object['data']['resultsPoling'] = json_decode(file_get_contents($object['data']['resultsPoling']), true);
                }
            }
        } catch (\Throwable $e) {
            $object = [];
        }
        return $object;
    }

    /**
     * Returns the last 10 digits of a phone number.
     *
     * @param $number
     *
     * @return bool|string
     */
    public static function getPhoneIndex($number)
    {
        if(!is_numeric(str_replace('+', '', $number))){
            return $number;
        }
        return substr($number, -10);
    }

    /**
     * Сброс зависших записей, которые не были корректно закрыты.
     * CreateCallFile — переходное состояние (Asterisk забирает call-файл за секунды), таймаут 120с.
     * endCall — вызов завершён, но не закрыт, таймаут 300с.
     * Активные состояния исходящего вызова (afterDialOut, startDial, EVENT_POLLING) — обзвон длится
     * минуты, поэтому строка старше часа означает потерю события завершения; таймаут 3600с.
     * InboundPolling — строка входящего вызова после потери событий, таймаут 900с (resetStuckInbound).
     */
    private function resetStuckCallFiles(): void
    {
        // CreateCallFile — короткий таймаут, call-файл обрабатывается за секунды.
        $this->doResetStuck(self::EVENT_CREATE_CALL_FILE, 120);
        // Остальные состояния — длинный таймаут, вызов мог идти долго.
        $this->doResetStuck(self::EVENT_END_CALL, 300);
        // Активные состояния исходящего вызова: обзвон длится минуты, поэтому строка старше часа
        // означает потерю события завершения. Без сброса она навсегда занимает слот каналов задачи.
        $this->doResetStuck(self::EVENT_AFTER_DIAL_OUT, 3600);
        $this->doResetStuck(self::EVENT_START_DIAL_IN, 3600);
        $this->doResetStuck(self::EVENT_POLLING, 3600, self::RESULT_FAIL_POLLING);
        // Строка входящего вызова, оставшейся открытой после потери событий.
        $this->resetStuckInbound(900);
    }

    /**
     * Сброс записей в конкретном состоянии, зависших дольше $timeout секунд.
     * @param string $result итоговый статус строки (по умолчанию FAIL)
     */
    private function doResetStuck(string $state, int $timeout, string $result = self::RESULT_FAIL): void
    {
        $stuckRows = TaskResults::find([
            'state = :state: AND closeTime = 0 AND changeTime < :cutoff:',
            'bind' => [
                'state'  => $state,
                'cutoff' => time() - $timeout,
            ]
        ]);
        foreach ($stuckRows as $row) {
            $this->logger->writeInfo([
                'action'     => 'resetStuckCall',
                'taskId'     => $row->taskId,
                'phone'      => $row->phone,
                'prevState'  => $row->state,
                'stuckSince' => date('Y-m-d H:i:s', (int)$row->changeTime),
            ]);
            $row->state      = self::EVENT_FAIL_ORIGINATE;
            $row->result     = $result;
            $row->closeTime  = time();
            $row->changeTime = time();
            $row->save();
        }
    }

    /**
     * Возвращает в работу строки, захваченные входящим вызовом (agi-bin/inbound-confirm.php)
     * и оставшиеся открытыми после потери событий: АТС перезапущена во время опроса,
     * абонент положил трубку, пока выполнялся захват, ошибка сохранения.
     *
     * Открытой такая строка может быть только пока идёт вызов: первый вопрос ограничен
     * TIMEOUT(absolute)=120, остальные — тремя воспроизведениями, отбойку закрывает
     * обработчик канала. Поэтому строка старше $timeout секунд — зависшая.
     *
     * Ответы опроса записаны — строка закрывается обычным путём завершения опроса
     * (saveStateData): вместе с ней закрываются строки того же вызова в других задачах и
     * остальные номера клиента. Ответов нет — пассажира не опросили, строка возвращается
     * в очередь обзвона.
     *
     * @param int $timeout
     * @return void
     */
    private function resetStuckInbound(int $timeout): void
    {
        $cutoff = time() - $timeout;
        // Сначала только id: закрытие строки тянет за собой строки того же вызова в других
        // задачах, а менять строки, ещё не посещённые курсором, нельзя — Phalcon отдаст null.
        $stuckIds = array_column(TaskResults::find([
            'conditions' => 'state = :state: AND closeTime = 0 AND changeTime < :cutoff:',
            'columns'    => 'id',
            'bind'       => [
                'state'  => self::EVENT_INBOUND_POLLING,
                'cutoff' => $cutoff,
            ]
        ])->toArray(), 'id');
        foreach ($stuckIds as $stuckId) {
            $row = TaskResults::findFirst((int)$stuckId);
            if (!$row || $row->state !== self::EVENT_INBOUND_POLLING || (int)$row->closeTime !== 0) {
                // Строку уже закрыли вместе с первой строкой этого вызова.
                continue;
            }
            $latestAnswer = null;
            $latestTs = 0.0;
            $callAnswers = [];
            if (!empty($row->linkedId)) {
                // Свежесть считаем только по оригиналам ответов: копии, созданные восстановлением,
                // получают текущий changeTime и не должны приниматься за активность живого вызова.
                // Оригинал — первое вхождение сигнатуры при обходе по id (копия вставляется позже).
                $seenKeys = [];
                $callAnswers = PolingResults::find([
                    'conditions' => 'phoneId = :phoneId: AND linkedId = :linkedId:',
                    'bind'       => ['phoneId' => $row->phoneId, 'linkedId' => $row->linkedId],
                    'order'      => 'id ASC',
                ])->toArray();
                foreach ($callAnswers as $a) {
                    $k = $this->inboundAnswerKey($a);
                    if (isset($seenKeys[$k])) {
                        continue;
                    }
                    $seenKeys[$k] = true;
                    $latestAnswer = $latestAnswer ?? $a;
                    $latestTs = max($latestTs, (float)$a['changeTime']);
                }
            }
            $this->logger->writeInfo([
                'action'     => 'resetStuckInbound',
                'taskId'     => $row->taskId,
                'phone'      => $row->phone,
                'linkedId'   => $row->linkedId,
                'answered'   => $latestAnswer ? 1 : 0,
                'stuckSince' => date('Y-m-d H:i:s', (int)$row->changeTime),
            ]);
            if ($latestAnswer && $latestTs >= $cutoff) {
                // Ответ ещё свежий — вызов, вероятно, идёт; строку закроет его завершение.
                continue;
            }
            if ($latestAnswer) {
                // Пассажир ответил, но событие завершения потеряно. Сначала копии ответов под задачу
                // строки, затем закрытие: если копирование не удалось, строка остаётся открытой и
                // следующий проход повторит (копирование идемпотентно). Закрывать без ответов нельзя.
                // $callAnswers уже прочитан выше (для защиты по свежести) — повторно не запрашиваем.
                if (!$this->copyInboundAnswers($callAnswers, (int)$row->taskId)) {
                    $this->logger->writeError(['action' => 'resetStuckInbound', 'state' => 'Fail copy answers, row left open', 'taskId' => $row->taskId, 'phoneId' => $row->phoneId]);
                    continue;
                }
                // Закрываем обычным путём. Передаём phoneId, а не phone: saveStateData сам выводит
                // phoneId через getPhoneIndex, и для форматированного номера поиск по phone не нашёл бы строку.
                $this->saveStateData(self::EVENT_POLLING_END, $row->phoneId, $row->taskId, [
                    'INBOUND' => '1',
                    'ID'      => $row->linkedId,
                    'CALL_ID' => $row->verboseCallId,
                    'TIME'    => time(),
                ]);
                continue;
            }
            if (self::isRemovedRow($row->params)) {
                // Номер исключили из задачи во время вызова — в очередь обзвона не возвращаем.
                $row->delete();
                continue;
            }
            // Пассажира не опросили — номер снова в очереди обзвона.
            $row->state         = self::EVENT_CREATE_TASK;
            $row->result        = '';
            $row->linkedId      = '';
            $row->verboseCallId = '';
            $row->closeTime     = 0;
            $row->changeTime    = time();
            $this->saveWithRetry($row);
        }
    }

    /**
     * Returns a slice of active tasks ready for dialing.
     * @return array
     */
    public function getSliceTask():array
    {
        $this->resetStuckCallFiles();
        $defDialPrefix = '';
        $settings = ModuleAutoDialer::findFirst(['columns' => 'defDialPrefix']);
        if($settings){
            $defDialPrefix = trim($settings->defDialPrefix);
        }
        $manager = $this->di->get('modelsManager');
        $parameters = [
            'models'     => [
                'Tasks' => Tasks::class,
            ],
            'conditions' => 'Tasks.state = :state:',
            'bind' => [
                'state'       => Tasks::STATE_OPEN,
                'resultState' => self::EVENT_CREATE_TASK,
            ],
            'columns'    => [
                'taskId'            => 'Tasks.id',
                'innerNum'          => 'MAX(Tasks.innerNum)',
                'innerNumType'      => 'MAX(Tasks.innerNumType)',
                'maxAttempt'        => 'MAX(Tasks.maxAttempt)',
                'tryInterval'       => 'MAX(Tasks.tryInterval)',
                'dialPrefix'        => 'MAX(Tasks.dialPrefix)',
                'attemptUntilSignal'=> 'MAX(Tasks.attemptUntilSignal)',
                'maxCountChannels'  => 'MAX(Tasks.maxCountChannels)',
                'isCallback'        => 'MAX(Tasks.isCallback)',
                'timeStart'         => 'MAX(Tasks.timeStart)',
                'timeEnd'           => 'MAX(Tasks.timeEnd)',
                'in_progress'       => 'SUM(IIF(TaskResults.state <> :resultState:, 1, 0))',
                'not_completed'     => 'SUM(IIF(TaskResults.closeTime IS NULL, 0, 1))',
            ],
            'order'      => 'Tasks.id',
            'group'      => 'Tasks.id',
            'joins'      => [
                'TaskResults' => [
                    0 => TaskResults::class,
                    1 => 'Tasks.id = TaskResults.taskId AND TaskResults.closeTime = 0',
                    2 => 'TaskResults',
                    3 => 'LEFT',
                ],
            ],
        ];
        $result = $manager->createBuilder($parameters)->getQuery()->execute()->toArray();
        unset($manager,$parameters);
        if(empty($result)){
            return $result;
        }
        // Клиенты с активными вызовами (по задачам). Ключ — taskId, значение — массив clientId.
        $busyClients = [];
        $taskIds = array_column($result, 'taskId');
        if(!empty($taskIds)){
            $busyRows = TaskResults::find([
                'taskId IN ({taskIds:array}) AND clientId <> :empty: AND state <> :state: AND closeTime = 0',
                'columns' => 'taskId, clientId',
                'bind' => [
                    'taskIds' => $taskIds,
                    'state'   => self::EVENT_CREATE_TASK,
                    'empty'   => '',
                ]
            ]);
            foreach ($busyRows as $row) {
                $busyClients[$row->taskId][$row->clientId] = true;
            }
            unset($busyRows);
        }

        $now = time();
        $candidatesByTask = [];
        if(!empty($taskIds)){
            $candidateRows = TaskResults::find([
                'taskId IN ({taskIds:array}) AND state = :state: AND closeTime = 0 AND timeCallAllow <= :time:',
                'columns' => 'id, taskId, phone, params, clientId, timeCallAllow, timeOffsetMinutes',
                'bind' => [
                    'taskIds' => $taskIds,
                    'state'   => self::EVENT_CREATE_TASK,
                    'time'    => $now,
                ],
                'order' => 'timeCallAllow ASC, id ASC',
            ]);
            foreach ($candidateRows as $row) {
                $candidatesByTask[$row->taskId][] = $row->toArray();
            }
            unset($candidateRows);
        }

        foreach ($result as $index => $taskData){
            if($taskData['not_completed'] == '0'){
                unset($result[$index]);
                $task = Tasks::findFirst(['id = :id:', 'bind' => ['id' => $taskData['taskId']]]);
                $task->state = Tasks::STATE_CLOSE;
                $task->save();
                continue;
            }
            $taskId = $taskData['taskId'];
            $candidate = DialingCandidateSelector::select(
                $candidatesByTask[$taskId] ?? [],
                $busyClients[$taskId] ?? [],
                $now,
                (int)$taskData['timeStart'],
                (int)$taskData['timeEnd']
            );
            $result[$index]['dialPrefix'] = empty($taskData['dialPrefix'])?$defDialPrefix:$taskData['dialPrefix'];
            if ($candidate === null) {
                $result[$index]['id'] = 0;
                $result[$index]['phone'] = '';
                continue;
            }

            $result[$index]['id'] = (int)$candidate['id'];
            $result[$index]['phone'] = $candidate['phone'] ?? '';
            if(!empty($candidate['params'])){
                $result[$index]['params'] = $candidate['params'];
            }
        }
        return $result;
    }

    // **************************************************************
    // REST CALLBACKS

    /**
     * Deletes a task and its results.
     * @param $id
     * @return array
     */
    public function deleteTask($id):array
    {
        $res = new PBXApiResult();
        $res->success = true;
        $this->beginTransaction();
        /** @var Tasks $task */
        $task = Tasks::findFirst(['id = :id:', 'bind' => ['id' => $id]]);
        if($task){
            $res->success = $task->delete();
        }
        if($res->success) {
            $results = TaskResults::find(['taskId = :taskId:', 'bind' => ['taskId' => $id]]);
            if($results->count() !== '0'){
                $res->success = $results->delete();
            }
        }
        if($res->success){
            $this->moduleDb->commit();
        }else{
            $this->moduleDb->rollback();
        }
        return $res->getResult();

    }

    /**
     * Adds or updates client(s).
     * @param $data
     * @return array
     */
    public function addClient($data):array
    {
        $res = new PBXApiResult();
        $this->beginTransaction();
        foreach ($data as $clientData){
            $existingKeys = array_column($clientData['properties'], 'value', 'key');
            if (!isset($existingKeys['NAME'])) {
                $clientData['properties'][] = [
                    "key" => 'NAME',
                    "value" => $clientData['name']??''
                ];
            }
            $clientData['crmId'] = trim($clientData['crmId']);
            $client = Clients::findFirst(['crmId = :crmId:', 'bind' => ['crmId' => $clientData['crmId']]]);
            if(!$client){
                $client = new Clients();
                $client->crmId = $clientData['crmId'];
            }
            $client->name = $clientData['name']??$client->name;
            $res->success = $client->save();
            $resultData = $client->toArray();
            if(!$res->success){
                break;
            }
            ClientsPhones::find(['clientId = :clientId:', 'bind' => ['clientId' => $client->id]])->delete();
            ClientsProperties::find(['clientId = :clientId:', 'bind' => ['clientId' => $client->id]])->delete();
            foreach ($clientData['phones'] as $phone){
                $phoneData = new ClientsPhones();
                $phoneData->clientId = $client->id;
                $phoneData->phone = $phone;
                $phoneData->phoneId = self::getPhoneIndex($phone);
                $phoneData->save();

                $resultData['phones'][] = $phoneData->toArray();
            }

            foreach ($clientData['properties'] as $property){
                $propertyData = new ClientsProperties();
                $propertyData->clientId = $client->id;
                $propertyData->key      = $property['key'];
                $propertyData->value    = $property['value'];
                $propertyData->save();

                $resultData['properties'][] = $propertyData->toArray();
            }
            $res->data[] = $resultData;
        }
        if($res->success){
            $this->moduleDb->commit();
        }else{
            $this->moduleDb->rollback();
        }
        return $res->getResult();
    }

    public function deleteClient($id):array
    {
        $res = new PBXApiResult();
        $this->beginTransaction();

        $id = trim($id);
        $client = Clients::findFirst(['crmId = :crmId:', 'bind' => ['crmId' => $id]]);
        if($client){
            ClientsPhones::find(['clientId = :clientId:', 'bind' => ['clientId' => $client->id]])->delete();
            ClientsProperties::find(['clientId = :clientId:', 'bind' => ['clientId' => $client->id]])->delete();
            $res->success = $client->delete();
        }else{
            $res->success = true;
        }

        if($res->success){
            $this->moduleDb->commit();
        }else{
            $this->moduleDb->rollback();
        }
        return $res->getResult();
    }

    /**
     * Finds client data by phone number.
     * @param $phone
     * @return array
     */
    public function findClientByPhone($phone):array
    {
        $res = new PBXApiResult();
        $manager = $this->di->get('modelsManager');
        $parameters = [
            'models'     => [
                'ClientsPhones' => ClientsPhones::class,
            ],
            'conditions' => 'ClientsPhones.phoneId = :phoneId:',
            'bind' => [
                'phoneId'     => self::getPhoneIndex($phone)
            ],
            'columns'    => [
                'key'            => 'ClientsProperties.key',
                'value'          => 'ClientsProperties.value',
                'clientName'     => 'Clients.name',
            ],
            'joins'      => [
                'Clients' => [
                    0 => Clients::class,
                    1 => 'ClientsPhones.clientId = Clients.crmId',
                    2 => 'Clients',
                    3 => 'LEFT',
                ],
                'ClientsProperties' => [
                    0 => ClientsProperties::class,
                    1 => 'ClientsPhones.clientId = ClientsProperties.clientId',
                    2 => 'ClientsProperties',
                    3 => 'LEFT',
                ],
            ],
        ];
        $rows = $manager->createBuilder($parameters)->getQuery()->execute()->toArray();

        // Добавляем Clients.name как параметр NAME первым элементом,
        // чтобы свойство с ключом NAME из ClientsProperties имело более высокий приоритет
        // (array_column в get-client-info.php берёт последнее значение при дублировании ключа)
        $data = [];
        $clientName = $rows[0]['clientName'] ?? '';
        if ($clientName !== '') {
            $data[] = ['key' => 'NAME', 'value' => $clientName];
        }
        foreach ($rows as $row) {
            if ($row['key'] !== null) {
                $data[] = ['key' => $row['key'], 'value' => $row['value']];
            }
        }
        $res->data = $data;
        $res->success = true;
        return $res->getResult();
    }

    /**
     * Adds or updates a polling survey.
     * @param $data
     * @return array
     */
    public function addPolling($data):array
    {
        $res = new PBXApiResult();
        $this->beginTransaction();

        $crmId = trim($data['crmId']??'');
        if(empty($crmId)){
            $maxPollingData = Polling::findFirst(['columns' => 'MAX(id) as id', 'order' => 'id DESC']);
            $crmId = ($maxPollingData)?($maxPollingData->id + 1):1;
        }
        $poll = Polling::findFirst(['crmId = :crmId:', 'bind' => ['crmId' => $crmId]]);
        if(!$poll){
            $poll = new Polling();
            $poll->crmId = $crmId;
        }
        foreach ($poll->toArray() as $key => $oldValue){
            $value = $data[$key]??$oldValue;
            $poll->writeAttribute($key, $value);
        }
        $res->success = $poll->save();
        if($res->success){
            $res = $this->addQuestion($poll, $data['questions']);
        }
        if($res->success){
            $res->data = $poll->toArray();
            $this->moduleDb->commit();
            try {
                PBX::dialplanReload();
            } catch (\Throwable $e) {
                $this->logger->writeError(['action' => __FUNCTION__, 'error' => $e->getMessage()]);
            }
        }else{
            $this->moduleDb->rollback();
        }
        return $res->getResult();
    }

    public function deletePolling($id)
    {
        $res = new PBXApiResult();
        $this->beginTransaction();

        $poll = Polling::findFirst(['id = :id:', 'bind' => ['id' => $id]]);
        $pResult  = $poll ? $poll->delete() : true;
        $qResult  = Question::find(['pollingId = :pollingId:', 'bind' => ['pollingId' => $id]])->delete();
        $qaResult = QuestionActions::find(['pollingId = :pollingId:', 'bind' => ['pollingId' => $id]])->delete();

        if($pResult && $qResult && $qaResult){
            $this->moduleDb->commit();
            $res->success = true;
        }else{
            $this->moduleDb->rollback();
        }

        return $res->getResult();
    }

    /**
     * Adds questions to a polling survey.
     * @param              $poll
     * @param              $questions
     * @return PBXApiResult
     */
    private function addQuestion($poll, $questions): PBXApiResult
    {
        $res = new PBXApiResult();
        $res->success = true;
        Question::find(['pollingId = :pollingId:', 'bind' => ['pollingId' => $poll->id]])->delete();
        QuestionActions::find(['pollingId = :pollingId:', 'bind' => ['pollingId' => $poll->id]])->delete();

        foreach ($questions as $index => $questionData) {
            if (!$res->success) {
                break;
            }
            $question = new Question();
            $question->pollingId    = $poll->id;
            $question->crmId        = empty($questionData['questionId'])?$index:$questionData['questionId'];
            $question->questionText = $questionData['questionText']??'';
            $question->questionFile = $questionData['questionFile']??'';
            $question->timeout      = ($questionData['timeout']??'')===''?5:$questionData['timeout'];
            $question->defPress     = $questionData['defPress']??'';
            $question->lang         = $questionData['lang']??'ru-RU';
            $question->type         = $questionData['type']??'';
            $res->success           = $question->save();
            if (!$res->success) {
                break;
            }
            foreach ($questionData['press'] as $pressData) {
                $press = new QuestionActions();
                $press->pollingId  = $poll->id;
                $press->questionId = $question->id;
                foreach ($press->toArray() as $key => $defValue) {
                    $value = $pressData[$key] ?? $defValue;
                    $press->writeAttribute($key, $value);
                }
                $res->success = $press->save();
                if (!$res->success) {
                    break;
                }
            }
        }
        return $res;
    }

    /**
     * Changes task data or creates a new task.
     * @param $taskId
     * @param $data
     * @param $createNew
     * @return PBXApiResult
     */
    public function changeTask($taskId, $data, $createNew = false):PBXApiResult
    {
        $res = new PBXApiResult();

        $hasCrmId = array_key_exists('crmId', $data);
        $crmId = trim((string)($data['crmId'] ?? ''));
        if ($hasCrmId || $createNew) {
            $data['crmId'] = $crmId;
        }
        $this->logger->writeInfo("changeTask: taskId=$taskId, crmId={$crmId}, createNew=" . ($createNew ? '1' : '0') . ', dataKeys=' . implode(',', array_keys($data)));
        if(empty($taskId) && empty($crmId)){
            $createNew = true;
            $task = null;
        }else{
            if(!empty($crmId)){
                $filter = ['crmId = :val:', 'bind' => ['val' => $crmId]];
            }else{
                $filter = ['id = :val:', 'bind' => ['val' => $taskId]];
            }
            /** @var Tasks $task */
            $task = Tasks::findFirst($filter);
        }
        if(!$task){
            if(!$createNew){
                $res->success = false;
                $res->data = ['error' => 'TaskNotFound'];
                return $res;
            }
            $task = new Tasks();
            unset($data['id']);
            $this->logger->writeInfo("changeTask: creating new task for crmId={$crmId}");
        }else{
            $this->logger->writeInfo("changeTask: found existing task id={$task->id}, crmId={$task->crmId}");
        }
        foreach ($task->toArray() as $key => $oldValue){
            $value = $data[$key]??$oldValue;
            $task->writeAttribute($key, $value);
        }
        if(empty($task->state)){
            $task->state         = Tasks::STATE_OPEN;
        }
        $res->success = $task->save();
        if(empty($task->crmId)){
            $task->crmId = $task->id;
            $res->success = $task->save();
        }
        if($res->success){
            $res->data = $task->toArray();
        }
        return $res;
    }

    /**
     * Returns task data by ID.
     * @param $id
     * @return array
     */
    public function getTask($id):array
    {
        $res = new PBXApiResult();
        $res->success = true;
        $task = Tasks::findFirst(['id = :id:', 'bind' => ['id' => $id]]);
        if($task){
            $res->data = $task->toArray();
            unset($task);
            $res->data['results'] = $this->saveResultInTmpFile(TaskResults::find(['taskId = :taskId:', 'bind' => ['taskId' => $id]])->toArray());
            $res->data['resultsPoling'] = $this->saveResultInTmpFile(PolingResults::find(['taskId = :taskId:', 'bind' => ['taskId' => $id]])->toArray());
        }else{
            $res->success = false;
        }
        return $res->getResult();
    }

    public function getTasks($state, $limit, $offset):array
    {
        $res = new PBXApiResult();
        $res->success = true;

        $filter = [
            'conditions' => '',
            'bind' => [],
            'order' => 'id'
        ];
        if(trim($state??'') !== ''){
            $filter['conditions'] = 'state = :state:';
            $filter['bind']['state'] = $state;
        }
        if(!empty($offset)){
            $filter['conditions'] .= ((!empty($filter['conditions']))?' AND ':'') . 'id > :offset:';
            $filter['bind']['offset'] = (int)$offset;
        }
        // Без лимита выборка отдаёт все задачи — их десятки тысяч, и ConnectorDB падает по памяти
        // при формировании ответа (OOM 128 МБ на АТС клиента). По умолчанию 1000, не больше 10000 —
        // как в getResults(); для остального используются limit/offset.
        $limit = (int)$limit;
        $filter['limit'] = ($limit > 0) ? min($limit, 10000) : 1000;
        $task = Tasks::find($filter);
        $res->data['results'] = $this->saveResultInTmpFile($task->toArray());
        return $res->getResult();
    }

    /**
     * Creates a new dialer task with phone numbers.
     * @param $data
     * @return array
     */
    public function addTask($data):array
    {
        $this->beginTransaction();
        $res = $this->changeTask($data['id']??'', $data, true);
        if($res->success){
            $data['id'] = (int)$res->data['id'];
            $res->success = min($res->success, $this->addTaskResults($data, $res->data));
        }else{
            $res->messages[] = 'fail save task';
        }
        if($res->success){
            $this->moduleDb->commit();
        }else{
            $this->moduleDb->rollback();
        }
        return $res->getResult();
    }

    /**
     * Ищет строку номера в задачах на обзвон и захватывает её для входящего вызова.
     * Подходят задачи со state 0 или 2, с опросом из $pollingIds, с датой отправления
     * в params.speach равной сегодняшней и без ранее данного ответа.
     *
     * @param $phoneId
     * @param $phone
     * @param $linkedId
     * @param $callId
     * @param $pollingIds
     * @return array ['taskId', 'pollingId', 'params'] либо ['reason']
     */
    public function startInboundPolling($phoneId, $phone, $linkedId, $callId, $pollingIds): array
    {
        $res = ['reason' => ''];
        // id опросов — числовые внутренние id (m_Polling.id), поэтому список можно подставить в запрос буквально.
        $pollingIds = array_values(array_unique(array_filter(array_map(static function ($id) {
            return preg_replace('/\D/', '', (string)$id);
        }, (array)$pollingIds), 'strlen')));
        if(empty($phoneId) || empty($pollingIds)){
            $res['reason'] = 'empty phoneId or polling filter';
            return $res;
        }
        $manager = $this->di->get('modelsManager');
        $parameters = [
            'models'     => [
                'TaskResults' => TaskResults::class,
            ],
            // Поиск идёт по индексу phoneId и не зависит от числа задач.
            'conditions' => "TaskResults.phoneId = :phoneId: AND Tasks.state IN ('0','2')"
                ." AND Tasks.innerNumType = :type: AND Tasks.innerNum IN ('" . implode("','", $pollingIds) . "')",
            'bind'       => [
                'phoneId' => $phoneId,
                'type'    => Tasks::TYPE_INNER_NUM_POLLING,
            ],
            'columns'    => [
                'id'                => 'TaskResults.id',
                'taskId'            => 'TaskResults.taskId',
                'phoneId'           => 'TaskResults.phoneId',
                'clientId'          => 'TaskResults.clientId',
                'params'            => 'TaskResults.params',
                'state'             => 'TaskResults.state',
                'linkedId'          => 'TaskResults.linkedId',
                'attemptNumber'     => 'TaskResults.attemptNumber',
                'timeCallAllow'     => 'TaskResults.timeCallAllow',
                'timeOffsetMinutes' => 'TaskResults.timeOffsetMinutes',
                'closeTime'         => 'TaskResults.closeTime',
                'taskState'         => 'Tasks.state',
                'pollingId'         => 'Tasks.innerNum',
            ],
            'joins'      => [
                'Tasks' => [
                    0 => Tasks::class,
                    1 => 'Tasks.id = TaskResults.taskId',
                    2 => 'Tasks',
                    3 => 'INNER',
                ],
            ],
            'order'      => 'TaskResults.taskId ASC, TaskResults.id ASC',
        ];
        $rows = $manager->createBuilder($parameters)->getQuery()->execute()->toArray();
        $byTask = [];
        foreach ($rows as $row) {
            $byTask[(int)$row['taskId']][] = $row;
        }
        // Открытые задачи раньше приостановленных, затем — с более ранним временем обзвона.
        uasort($byTask, static function (array $a, array $b): int {
            $sa = ((int)$a[0]['taskState'] === Tasks::STATE_OPEN) ? 0 : 1;
            $sb = ((int)$b[0]['taskState'] === Tasks::STATE_OPEN) ? 0 : 1;
            if ($sa !== $sb) {
                return $sa <=> $sb;
            }
            $ta = (int)min(array_column($a, 'timeCallAllow'));
            $tb = (int)min(array_column($b, 'timeCallAllow'));

            return $ta !== $tb ? $ta <=> $tb : (int)$a[0]['taskId'] <=> (int)$b[0]['taskId'];
        });

        $matched = [];
        foreach ($byTask as $taskId => $taskRows) {
            $latest = end($taskRows);
            if (self::isRemovedRow($latest['params'])) {
                $res['reason'] = 'phone removed from task';
                continue;
            }
            $params = @unserialize((string)($latest['params'] ?? ''), ['allowed_classes' => false]);
            $speach = is_array($params) ? (string)($params['speach'] ?? '') : '';
            if (!InboundDepartureDate::isToday($speach)) {
                $res['reason'] = 'departure date is not today';
                continue;
            }
            $decided = PolingResults::count([
                'taskId = :taskId: AND phoneId = :phoneId: AND questionCrmId IN ({questions:array}) AND exten IN ({keys:array})',
                'bind' => [
                    'taskId'   => $taskId,
                    'phoneId'  => $phoneId,
                    'questions' => ['0', '-0'],
                    'keys'     => ['1', '0'],
                ],
            ]);
            if ($decided > 0) {
                $res['reason'] = 'decision already recorded';
                continue;
            }
            $activeCall = false;
            foreach ($taskRows as $row) {
                if ((int)$row['closeTime'] === 0 && $row['state'] !== self::EVENT_CREATE_TASK) {
                    // По номеру уже идёт исходящий вызов.
                    $activeCall = true;
                }
            }
            if ($activeCall) {
                $res['reason'] = 'outbound call in progress';
                continue;
            }
            $matched[$taskId] = $taskRows;
        }
        if(empty($matched)){
            if(empty($byTask)){
                // Номер не найден ни в одной открытой/паузной задаче с опросом из списка.
                $res['reason'] = 'no task rows for phoneId with this poll';
            }
            // Причина полезна для диагностики: логируем и отсутствие строк, и отказ по условиям.
            $this->logger->writeInfo(['action' => __FUNCTION__, 'phoneId' => $phoneId, 'linkedId' => $linkedId, 'reason' => $res['reason']]);
            return $res;
        }

        try {
            $this->beginTransaction();
            foreach ($matched as $taskId => $taskRows) {
                $claimed = false;
                foreach ($taskRows as $row) {
                    if ((int)$row['closeTime'] !== 0 || $row['state'] !== self::EVENT_CREATE_TASK) {
                        continue;
                    }
                    $this->moduleDb->execute(
                        'UPDATE m_TaskResults SET state = ?, linkedId = ?, verboseCallId = ?, changeTime = ? WHERE id = ?',
                        [self::EVENT_INBOUND_POLLING, $linkedId, $callId, microtime(true), (int)$row['id']]
                    );
                    $claimed = true;
                }
                if (!$claimed) {
                    // Все попытки исчерпаны — создаём строку для входящего вызова.
                    // timeCallAllow = 0: строка сразу захвачена, в отборе на обзвон не участвует.
                    $latest = end($taskRows);
                    $this->moduleDb->execute(
                        'INSERT INTO m_TaskResults (taskId, phoneId, phone, clientId, params, state, result, linkedId,'
                        .' verboseCallId, changeTime, closeTime, attemptNumber, timeCallAllow, timeOffsetMinutes)'
                        .' VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                        [
                            $taskId,
                            $phoneId,
                            $phone,
                            (string)$latest['clientId'],
                            (string)$latest['params'],
                            self::EVENT_INBOUND_POLLING,
                            '',
                            $linkedId,
                            $callId,
                            microtime(true),
                            0,
                            max(array_column($taskRows, 'attemptNumber')) + 1,
                            0,
                            $latest['timeOffsetMinutes'],
                        ]
                    );
                }
            }
            $this->moduleDb->commit();
        } catch (\Throwable $e) {
            $this->moduleDb->rollback();
            $this->logger->writeError(['action' => __FUNCTION__, 'error' => $e->getMessage()]);
            return ['reason' => 'database error'];
        }

        $primaryId = array_key_first($matched);
        $latest = end($matched[$primaryId]);
        $this->logger->writeInfo([
            'action' => __FUNCTION__,
            'phoneId' => $phoneId,
            'linkedId' => $linkedId,
            'taskId' => $primaryId,
            'pollingId' => (string)$latest['pollingId'],
            'tasks' => array_keys($matched),
        ]);

        return ['taskId' => $primaryId, 'pollingId' => (string)$latest['pollingId'], 'params' => (string)$latest['params']];
    }

    /**
     * Closes task results for a phone number by external signal.
     * @param $data
     * @return array
     */
    public function taskSignalClose($data):array
    {
        $this->beginTransaction();
        $res = new PBXApiResult();
        $data['phoneId'] = self::getPhoneIndex($data['phone']??'');
        if(empty($data['phoneId'])){
            $res->messages[] = 'error phone';
            return $res->getResult();
        }
        $taskId  = $data['taskId']??'';
        $conditions = 'closeTime = 0 AND phoneId = :phoneId:';
        $bind = ['phoneId' => $data['phoneId']];
        if(!empty($taskId)){
            $conditions .= ' AND taskId = :taskId:';
            $bind['taskId'] = $taskId;
        }
        $data['filter'] = ['conditions' => $conditions, 'bind' => $bind];
        $res->data = $data;
        $res->success = true;
        /** @var TaskResults $resultTask */
        $results = TaskResults::find($data['filter']);
        foreach($results as $resultTask){
            $resultTask->result = self::RESULT_SUCCESS_EXTERNAL_SIGNAL;
            $resultTask->changeTime = time();
            $resultTask->closeTime  = time();
            if(!$resultTask->save()){
                $res->success = false;
                $res->messages[] = $resultTask->getMessages();
                break;
            }
            $clientTaskResults = TaskResults::find([
                'closeTime = 0 AND clientId = :clientId: AND taskId = :taskId:',
                'bind' => ['clientId' => $resultTask->clientId, 'taskId' => $resultTask->taskId]
            ]);
            foreach($clientTaskResults as $clientTaskResult){
                $clientTaskResult->result = self::RESULT_SUCCESS_EXTERNAL_SIGNAL;
                $clientTaskResult->changeTime = time();
                $clientTaskResult->closeTime  = time();
                if(!$clientTaskResult->save()){
                    $res->success = false;
                    $res->messages[] = $clientTaskResult->getMessages();
                    break;
                }
            }
        }
        if($res->success){
            $this->moduleDb->commit();
        }else{
            $res->messages[] = 'fail save result';
            $this->moduleDb->rollback();
        }
        return $res->getResult();
    }

    /**
     * Returns dialing results changed since the given timestamp.
     * @param $changeTime
     * @return array
     */
    public function getResults($changeTime):array
    {
        $res = new PBXApiResult();
        $res->success = true;
        $filter = [
            'conditions' => 'changeTime >= :changeTime:',
            'limit' => 10000,
            'bind' => [
                'changeTime' => $changeTime,
            ],
            'order' => 'changeTime'
        ];
        $res->data['results'] = $this->saveResultInTmpFile(TaskResults::find($filter)->toArray());
        return $res->getResult();
    }

    /**
     * Serializes data and saves it to a temporary file.
     * @param array $data
     * @return string
     */
    private function saveResultInTmpFile(array $data):string
    {
        return self::saveInTmpFile($data);
    }

    /**
     * Serializes data and saves it to a temporary file.
     * @param array $data
     * @return string
     */
    public static function saveInTmpFile(array $data):string
    {
        try {
            $res_data = json_encode($data, JSON_THROW_ON_ERROR);
        }catch (\JsonException $e){
            return '';
        }
        $downloadCacheDir = '/tmp/';
        $tmpDir           = '/tmp/';
        $di = MikoPBXVersion::getDefaultDi();
        if ($di) {
            $dirsConfig = $di->getShared('config');
            $tmoDirName = $dirsConfig->path('core.tempDir') . '/ModuleAutoDialer';
            Util::mwMkdir($tmoDirName);
            chown($tmoDirName, 'www');
            if (file_exists($tmoDirName)) {
                $tmpDir = $tmoDirName;
            }

            $downloadCacheDir = $dirsConfig->path('www.downloadCacheDir');
            if (!file_exists($downloadCacheDir)) {
                $downloadCacheDir = '';
            }
        }
        $fileBaseName = md5(microtime(true));
        // "temp-" in the filename is necessary for the file to be automatically deleted after 5 minutes.
        $filename = $tmpDir . '/temp-' . $fileBaseName;
        file_put_contents($filename, $res_data);
        if (!empty($downloadCacheDir)) {
            $linkName = $downloadCacheDir . '/' . $fileBaseName;
            // For automatic file deletion.
            // A file with such a symlink will be deleted after 5 minutes by cron.
            Util::createUpdateSymlink($filename, $linkName, true);
        }
        chown($filename, 'www');
        return $filename;
    }

    /**
     * Returns polling results changed since the given timestamp.
     * @param $changeTime
     * @return array
     */
    public function getResultsPolling($changeTime):array
    {
        $res = new PBXApiResult();
        $res->success = true;
        $filter = [
            'conditions' => 'changeTime >= :changeTime:',
            'limit' => 10000,
            'bind' => [
                'changeTime' => $changeTime,
            ],
            'order' => 'changeTime'
        ];
        $res->data['results'] = $this->saveResultInTmpFile(PolingResults::find($filter)->toArray());
        return $res->getResult();
    }

    /**
     * Returns list of polling surveys.
     * @param array $filter
     * @return array
     */
    public function getPolling(array $filter = []):array
    {
        $res = new PBXApiResult();
        $res->success = true;

        $task = Polling::find($filter);
        $res->data['results'] = $this->saveResultInTmpFile($task->toArray());
        return $res->getResult();
    }

    /**
     * Returns polling survey details by ID.
     * @param  $id
     * @return array
     */
    public function getPollingById($id):array
    {
        $res = new PBXApiResult();
        $res->success = true;

        $pollingRecord = Polling::findFirst(['id = :id:', 'bind' => ['id' => $id]]);
        if (!$pollingRecord) {
            $res->success = false;
            return $res->getResult();
        }
        $polling = $pollingRecord->toArray();
        $filter = [
            'pollingId = :id:',
            'columns' => ['id', 'questionText', 'questionFile', 'lang'],
            'bind' => [
                'id'=> $id
            ]
        ];
        $polling['questions'] = Question::find($filter)->toArray();

        foreach ($polling['questions'] as &$question){
            $filter = [
                'questionId=:questionId: AND pollingId = :id:',
                'columns' => ['key', 'action', 'value', 'valueOptions', 'nextQuestion'],
                'bind' => [
                    'id'=> $id,
                    'questionId' => $question['id']]
            ];
            $question['press'] = QuestionActions::find($filter);
        }
        unset($question);

        $res->data['results'] = $this->saveResultInTmpFile($polling);
        return $res->getResult();
    }

    /**
     * Populates the task results table with phone numbers for dialing.
     * @param array $data Task data including 'id' and 'numbers'
     * @param mixed $errorMsg Error messages output (passed by reference)
     * @return bool
     */
    private function addTaskResults($data, &$errorMsg):bool
    {
        $result = true;
        $indexPhones = [];
        // Hashmap for fast phoneId lookup: phoneId => key in $indexPhones
        $phoneIdIndex = [];
        foreach ($data['numbers'] as $numData){
            if(is_array($numData)){
                $number = $numData['number']??'';
                if(empty($number)){
                    continue;
                }
                $phoneId = self::getPhoneIndex($number);
                // Skip duplicate phoneId — keep the first occurrence
                if (isset($phoneIdIndex[$phoneId])) {
                    continue;
                }
                try {
                    $timeOffsetMinutes = DialingWindow::normalizeOffset(
                        array_key_exists('TimeOffset', $numData) ? $numData['TimeOffset'] : null
                    );
                } catch (\InvalidArgumentException $e) {
                    $errorMsg = [
                        'error' => "Invalid TimeOffset for phone {$number}: {$e->getMessage()}",
                        'phone' => $number,
                    ];
                    return false;
                }
                $key = count($indexPhones);
                $indexPhones[$key] = [
                    'phone'         => $number,
                    'phoneId'       => $phoneId,
                    'timeCallAllow' => (string)($numData['timeCallAllow']??''),
                    'timeOffsetMinutes' => $timeOffsetMinutes,
                    'clientId'      => (string)($numData['clientId']??''),
                    'params'        => serialize($numData['params']??'')
                ];
                $phoneIdIndex[$phoneId] = $key;
            }else{
                $phoneId = self::getPhoneIndex($numData);
                // Skip duplicate phoneId — keep the first occurrence
                if (isset($phoneIdIndex[$phoneId])) {
                    continue;
                }
                $key = count($indexPhones);
                $indexPhones[$key] = [
                    'phone'         => $numData,
                    'phoneId'       => $phoneId,
                    'timeCallAllow' => '',
                    'timeOffsetMinutes' => null,
                    'clientId'      => '',
                    'params'        => ''
                ];
                $phoneIdIndex[$phoneId] = $key;
            }
        }

        /** @var TaskResults $oldResult */
        $oldResultsTask = TaskResults::find([
            'conditions' => 'taskId = :taskId:',
            'bind' => ['taskId' => $data['id']]
        ]);
        $existingPhones = [];
        foreach ($oldResultsTask as $oldResult){
            $indexRow = $phoneIdIndex[$oldResult->phoneId] ?? false;
            if($indexRow === false){
                // Номера больше нет в списке. Не обзвоненную строку удаляем, строку состоявшейся
                // (или идущей) попытки сохраняем с меткой — иначе теряется история обзвона.
                // Строка, закрытая внешним сигналом, остаётся в CreateTask, но результат у неё есть.
                if($oldResult->state === self::EVENT_CREATE_TASK && empty($oldResult->result)){
                    $oldResult->delete();
                }elseif(!self::isRemovedRow($oldResult->params)){
                    $oldResult->params = self::markRemoved($oldResult->params);
                    $oldResult->save();
                }
                continue;
            }
            if(intval($oldResult->closeTime) > 0 && self::isRemovedRow($oldResult->params)){
                // История прошлого включения номера в задачу. Номер вернули в список — он обзванивается заново.
                continue;
            }
            // Номер уже представлен строкой (или несколькими — повторные попытки, строка
            // входящего вызова): не вставляем его заново, сами строки не удаляем.
            $existingPhones[$oldResult->phoneId] = true;
            if(intval($oldResult->closeTime) < 1 ){
                // Каждую открытую строку номера обновляем данными из 1С.
                $oldResult->params        = $indexPhones[$indexRow]['params'];
                $oldResult->clientId      = $indexPhones[$indexRow]['clientId'];
                $oldResult->timeCallAllow = $this->getTimestampFromDate($indexPhones[$indexRow]['timeCallAllow']);
                $oldResult->timeOffsetMinutes = $indexPhones[$indexRow]['timeOffsetMinutes'];
                $oldResult->changeTime    = microtime(true);
                $oldResult->save();
            }
        }

        // Remove already existing numbers from the insert list.
        foreach ($indexPhones as $key => $numData) {
            if (isset($existingPhones[$numData['phoneId']])) {
                unset($indexPhones[$key]);
            }
        }

        // Batch insert new phone numbers via raw SQL
        if (!empty($indexPhones)) {
            $taskId     = (int)$data['id'];
            $state      = self::EVENT_CREATE_TASK;
            $changeTime = microtime(true);
            $batchSize  = self::BATCH_INSERT_SIZE;
            $columns    = 'taskId, phoneId, phone, clientId, params, state, changeTime, closeTime, timeOffsetMinutes, timeCallAllow';
            $batch      = [];
            $binds      = [];
            $count      = 0;

            foreach ($indexPhones as $numData) {
                $batch[]  = '(?,?,?,?,?,?,?,?,?,?)';
                $binds[]  = $taskId;
                $binds[]  = $numData['phoneId'];
                $binds[]  = $numData['phone'];
                $binds[]  = $numData['clientId'];
                $binds[]  = $numData['params'];
                $binds[]  = $state;
                $binds[]  = $changeTime;
                $binds[]  = 0;
                $binds[]  = $numData['timeOffsetMinutes'];
                $binds[]  = $this->getTimestampFromDate($numData['timeCallAllow']);
                $count++;

                if ($count >= $batchSize) {
                    $sql = "INSERT INTO m_TaskResults ($columns) VALUES " . implode(',', $batch);
                    try {
                        $this->moduleDb->execute($sql, $binds);
                    } catch (Exception $e) {
                        $errorMsg = [$e->getMessage()];
                        $result = false;
                        break;
                    }
                    $batch = [];
                    $binds = [];
                    $count = 0;
                }
            }
            // Flush remaining batch
            if ($result && !empty($batch)) {
                $sql = "INSERT INTO m_TaskResults ($columns) VALUES " . implode(',', $batch);
                try {
                    $this->moduleDb->execute($sql, $binds);
                } catch (Exception $e) {
                    $errorMsg = [$e->getMessage()];
                    $result = false;
                }
            }
        }

        return $result;
    }

    /**
     * Строка номера, исключённого из задачи: хранится как история, в обзвоне и опросах не участвует.
     * @param mixed $params сериализованные параметры строки
     * @return bool
     */
    private static function isRemovedRow($params):bool
    {
        $data = @unserialize((string)$params, ['allowed_classes' => false]);
        return is_array($data) && isset($data[self::PARAM_REMOVED]);
    }

    /**
     * Добавляет в параметры строки метку исключения номера из задачи.
     * @param mixed $params сериализованные параметры строки
     * @return string
     */
    private static function markRemoved($params):string
    {
        $data = @unserialize((string)$params, ['allowed_classes' => false]);
        $data = is_array($data) ? $data : [];
        $data[self::PARAM_REMOVED] = time();
        return serialize($data);
    }

    private function getTimestampFromDate($dateString):int
    {
        // Может прийти null (например, у номера нет timeCallAllow): типизированный параметр
        // превратил бы это в TypeError посреди транзакции addTask, поэтому приводим к строке.
        $dateString = (string)$dateString;
        $db_tz = PbxSettings::getValueByKey('PBXTimezone');
        $timezone = new \DateTimeZone($db_tz);
        $date = \DateTime::createFromFormat('d.m.Y H:i:s', $dateString, $timezone);
        if ($date) {
            $timestamp = $date->format('U');
        } else {
            $timestamp = 0;
        }
        return $timestamp;
    }


}

if(isset($argv) && count($argv) !== 1
    && Util::getFilePathByClassName(ConnectorDB::class) === $argv[0]){
    ConnectorDB::startWorker($argv??[]);
}
