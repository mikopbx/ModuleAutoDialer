# Тестирование ModuleAutoDialer

## Требования

Интеграционные и E2E-тесты запускаются **на PBX-сервере**, поскольку им нужны REST API модуля, Asterisk, Beanstalk и БД. Чистые тесты расчёта временных окон и выбора кандидата можно запускать локально.

- **Сервер:** `serber@boffart.miko.ru`
- **Путь модуля:** `/storage/usbdisk1/mikopbx/custom_modules/ModuleAutoDialer/`
- **Модуль должен быть включён** в веб-интерфейсе MikoPBX

> **Важно:** если тест выбросит необработанное исключение, MikoPBX автоматически отключит модуль. Включить обратно — через веб-интерфейс.

## Типы тестов

| Тип | Каталог | Что тестирует | Зависимости |
|---|---|---|---|
| Pure unit | `tests/unit/test-dialing-*.php` | Расчёт времени и выбор кандидата | Локальный PHP, без PBX |
| Unit/Integration | `tests/unit/` | REST API, ORM, хранение и выбор номера | REST API, ConnectorDB воркер, БД |
| E2E | `tests/e2e/` | Полный цикл звонка: SIP-регистрация, вызов, результат | Asterisk, PJSUA, AMI, SIP-транк |

## Развёртывание тестов на сервер

```bash
scp -r tests/ serber@boffart.miko.ru:/storage/usbdisk1/mikopbx/custom_modules/ModuleAutoDialer/tests/
```

Или отдельный файл:

```bash
scp tests/unit/test-api-tasks.php \
  serber@boffart.miko.ru:/storage/usbdisk1/mikopbx/custom_modules/ModuleAutoDialer/tests/unit/
```

## Запуск тестов

### Все тесты (unit + e2e)

```bash
ssh serber@boffart.miko.ru \
  "php -f /storage/usbdisk1/mikopbx/custom_modules/ModuleAutoDialer/tests/run-all.php 2>&1 | grep -v '^php.backend'"
```

### Только unit/integration

```bash
ssh serber@boffart.miko.ru \
  "php -f /storage/usbdisk1/mikopbx/custom_modules/ModuleAutoDialer/tests/run-all.php unit 2>&1 | grep -v '^php.backend'"
```

### Только E2E

```bash
ssh serber@boffart.miko.ru \
  "php -f /storage/usbdisk1/mikopbx/custom_modules/ModuleAutoDialer/tests/run-all.php e2e 2>&1 | grep -v '^php.backend'"
```

### Отдельный тест

```bash
ssh serber@boffart.miko.ru \
  "php -f /storage/usbdisk1/mikopbx/custom_modules/ModuleAutoDialer/tests/unit/test-api-tasks.php 2>&1 | grep -v '^php.backend'"
```

## Конфигурация: `e2e-config.php`

| Параметр | Значение | Описание |
|---|---|---|
| `api_url` | `http://127.0.0.1/pbxcore/api/module-dialer/v1` | REST API модуля |
| `sip_client` | `SIP-1692280724`, порт 5080 | SIP-транк, принимает исходящие вызовы |
| `sip_operator` | `228`, порт 5082 | Внутренний номер оператора |
| `dial_prefix` | `999` | Префикс маршрута AutoDialer |
| `test_phone` | `79990000228` | Тестовый номер клиента |

`test-polling-ivr` и `test-retry` создают собственный опрос через `POST /polling` и удаляют его в конце, поэтому заранее заводить опрос в БД не нужно. Вопрос озвучивается через TTS, так что на АТС должен быть настроен TTS-сервис модуля.

## Настройка PBX для E2E тестов

1. SIP-транк `SIP-1692280724` настроен в MikoPBX
2. Исходящий маршрут с префиксом `999` направлен на этот транк
3. Внутренний номер `228` существует
4. Бинарники `pjsua-linux-*` в `tests/bin/` имеют `chmod +x` и собраны текущим `build-pjsua.sh` (старые musl-сборки без патча pjlib периодически падают с SIGSEGV)
5. AMI-доступ: логин `phpagi` / пароль `phpagi`, порт 5038

`test-inbound-polling` отдельной подготовки не требует. Входящий вызов он имитирует через AMI Originate: Asterisk звонит транку `SIP-1692280724`, pjsua отвечает, и канал передаётся в диалплан. Чтобы воспроизвести рабочее подключение (AGI вызывается из подпрограммы и возвращает вызов командой `Return`), тест на время прогона создаёт два приложения диалплана — `7770071` («маршрут»: `Gosub` на подконтекст, затем `Goto(internal,228,1)`) и `7770072` (вызов `inbound-confirm.php` с аргументом `polling=<id>`) — и удаляет их в конце. Для сценариев с возвратом в маршрут тестовый оператор `228` должен быть зарегистрирован на pjsua.

## Структура тестового фреймворка

```
tests/
  lib/
    TestRunner.php    — assert-функции и TestRunner (try/catch обёртка)
    ApiClient.php     — HTTP-клиент REST API (curl)
    PjsuaManager.php  — управление SIP-клиентом pjsua (E2E)
    AmiHelper.php     — AMI-клиент для DTMF и каналов (E2E)
  unit/
    test-api-tasks.php                 — CRUD, частичный PUT и upsert задач
    test-api-clients.php               — CRUD клиентов
    test-data-integrity.php            — целостность данных в БД
    test-dialing-window.php            — UTC-смещения и обычные/ночные окна
    test-dialing-candidate-selector.php — выбор следующего допустимого номера
    test-time-offset-storage-contract.php — контракт модели и записи смещения
    test-time-offset-api.php           — сохранение 300/0/-240/NULL через REST
    test-time-offset-selection.php     — фактический выбор номера воркером
    test-task-removed-phones.php       — номера, исключённые из задачи при переотправке
    test-inbound-departure-date.php    — разбор даты отправления из params.speach
    test-inbound-start.php             — захват строки задачи для входящего вызова
    test-inbound-dialplan.php          — контексты и строки диалплана входящего вызова
  e2e/
    test-basic-call.php      — базовый исходящий звонок
    test-callback.php        — callback-режим
    test-retry.php           — повторные попытки дозвона
    test-client-grouping.php — группировка номеров по clientId
    test-polling-ivr.php     — IVR-опрос с DTMF
    test-working-hours.php   — рабочее время (timeStart/timeEnd)
    test-inbound-polling.php — входящий вызов запускает опрос задачи
  e2e-config.php   — параметры подключения
  run-all.php      — запуск всех тестов
```

### Что проверяют тесты часовых поясов

| Тест | Где запускается | Проверка |
|---|---|---|
| `test-dialing-window.php` | локально или на PBX | Нормализация UTC+5, UTC−4, дробных значений; ноль/NULL как время АТС; границы; окно через полночь |
| `test-dialing-candidate-selector.php` | локально или на PBX | Пропуск номера вне окна, `timeCallAllow`, блокировка занятого `clientId` |
| `test-time-offset-storage-contract.php` | локально | Наличие поля модели и всех путей сохранения `TimeOffset` |
| `test-time-offset-api.php` | PBX | Реальная колонка БД, значения `300`, `0`, `-240`, `NULL`, отказ на ошибочном вводе |
| `test-time-offset-selection.php` | PBX | Первый номер вне окна не блокирует второй допустимый номер |

Selection-тест использует несуществующий внутренний номер `99999`, поэтому Worker выполняет выбор, но реальный звонок не создаётся. Созданные тестом задачи удаляются в секции cleanup.

Локальные чистые тесты:

```bash
php tests/unit/test-dialing-window.php
php tests/unit/test-dialing-candidate-selector.php
php tests/unit/test-time-offset-storage-contract.php
```

Интеграционные проверки на PBX:

```bash
MODULE=/storage/usbdisk1/mikopbx/custom_modules/ModuleAutoDialer

ssh serber@boffart.miko.ru "cd $MODULE && php tests/unit/test-time-offset-api.php"
ssh serber@boffart.miko.ru "cd $MODULE && php tests/unit/test-time-offset-selection.php"
ssh serber@boffart.miko.ru "cd $MODULE && php tests/unit/test-api-tasks.php"
ssh serber@boffart.miko.ru "cd $MODULE && php tests/unit/test-inbound-start.php"
ssh serber@boffart.miko.ru "cd $MODULE && php tests/unit/test-inbound-dialplan.php"
```

### Что проверяют тесты входящего вызова

| Тест | Где запускается | Проверка |
|---|---|---|
| `test-task-removed-phones.php` | локально или на PBX (на заглушках ядра, без рабочей базы) | Строка с результатом сохраняется с меткой, необзвоненная удаляется; вернувшийся номер обзванивается заново, но не во время вызова; по исключённому номеру нет повтора, входящего опроса и возврата зависшей строки в очередь |
| `test-inbound-departure-date.php` | локально или на PBX | Оба формата `speach`, отказ на пустом и неверном значении, сравнение с сегодняшней датой |
| `test-inbound-start.php` | PBX | Захват строки в задаче на паузе; пропуск неверной даты, чужого опроса, закрытой задачи и уже данного ответа; новая строка при исчерпанных попытках (`timeCallAllow = 0`); закрытие без новой попытки; копия ответов во вторую задачу; зависшая захваченная строка без ответов возвращается в очередь, с ответами закрывается вместе со строками того же вызова в других задачах; свежая захваченная строка не трогается |
| `test-inbound-dialplan.php` | PBX | Контексты разбираются по блокам: `dialer-inbound-return` закрывает строку и снимает переменные опроса, `dialer-inbound-hangup` проверяет `M_TASK_ID` перед AGI; клавиша `2` и возврат по таймауту в первом вопросе; счётчик повторов при переходе к другому вопросу: по клавише сбрасывается всегда, без нажатия — только для входящего |
| `test-inbound-polling.php` | PBX | Пять сценариев входящего вызова: подтверждение (ответ с префиксом `-`), клавиша `2` с возвратом в маршрут, нет ввода, отбойка во время вопроса, дата отправления не сегодня |

`test-inbound-start.php` использует несуществующие id опросов (`999901`, `999902`) и задачи на паузе или закрытые: диалплан не перегенерируется, ничего не обзванивается. Интеграционные тесты входящего вызова требуют, чтобы модуль на стенде был включён — воркер `ConnectorDB` выполняет захват строки.

При проверке ответов опроса тесты фильтруют `resultsPoling` по номеру телефона: id удалённых задач в SQLite могут использоваться повторно, и старые записи опроса попадают в ответ `GET /task/{id}` новой задачи с тем же id.

## Написание новых тестов

```php
<?php
require_once __DIR__ . '/../lib/TestRunner.php';
require_once __DIR__ . '/../lib/ApiClient.php';

$config = require __DIR__ . '/../e2e-config.php';
$api = new ApiClient($config['api_url']);
$runner = new TestRunner('My Test Suite');

$runner->run('test name', function() use ($api) {
    $result = $api->getTasks();
    assertTrue($result['result'] ?? false, 'tasks loaded');
    // assertEq($expected, $actual, 'message')
    // assertContains($needle, $haystack, 'message')
    // assertNotEmpty($value, 'message')
    // assertFalse($actual, 'message')
});

exit($runner->exitCode());
```

## Ручное тестирование REST API

См. [curl-examples.md](curl-examples.md) — примеры curl-запросов для ручной проверки каждого эндпоинта.
