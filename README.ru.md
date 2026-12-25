# rasuvaeff/yii3-outbox-clickhouse

[![Stable Version](https://poser.pugx.org/rasuvaeff/yii3-outbox-clickhouse/v/stable)](https://packagist.org/packages/rasuvaeff/yii3-outbox-clickhouse)
[![Total Downloads](https://poser.pugx.org/rasuvaeff/yii3-outbox-clickhouse/downloads)](https://packagist.org/packages/rasuvaeff/yii3-outbox-clickhouse)
[![Build](https://github.com/rasuvaeff/yii3-outbox-clickhouse/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/yii3-outbox-clickhouse/actions)
[![Static analysis](https://github.com/rasuvaeff/yii3-outbox-clickhouse/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/yii3-outbox-clickhouse/actions)
[![Psalm Level](https://shepherd.dev/github/rasuvaeff/yii3-outbox-clickhouse/level.svg)](https://shepherd.dev/github/rasuvaeff/yii3-outbox-clickhouse)
[![License](https://poser.pugx.org/rasuvaeff/yii3-outbox-clickhouse/license)](https://packagist.org/packages/rasuvaeff/yii3-outbox-clickhouse)
[English version](README.md)

Пакетный экспортёр в ClickHouse для
[`rasuvaeff/outbox`](https://github.com/rasuvaeff/outbox). Воркер
вычитывает outbox и делает крупные пакетные вставки в ClickHouse, поэтому путь
запроса остаётся быстрым и надёжным, а сбои ClickHouse поглощаются механизмами
retry'а outbox'а. **Domain-агностичен** — переиспользуйте его для A/B-аналитики,
аудит-логов, продуктовых событий и любых append-only данных.

> Используете AI-ассистента? В [llms.txt](llms.txt) — компактный API-справочник,
> которым можно поделиться с моделью.

## Почему не писать в ClickHouse из запроса?

Сброс на каждый запрос порождает одну маленькую вставку на запрос — ClickHouse
плохо переносит множество мелких вставок, а авария ClickHouse ломает сам запрос.
Этот пакет вместо этого батчит **между** запросами из долговечного outbox и
повторяет попытки при сбоях. Для request-scoped прямого sink'а см.
`rasuvaeff/yii3-ab-testing-clickhouse`.

## Требования

- PHP 8.3+
- `rasuvaeff/outbox` ^1.0, `rasuvaeff/clickhouse-toolkit` ^1.6
- `symfony/console` ^6.4 || ^7.0 — жёсткая зависимость, ставится каждому
  потребителю; на ней построена команда воркера
- PSR-18 HTTP-клиент + PSR-17 фабрики (например `guzzlehttp/guzzle`)
- Опционально: `ext-pcntl`, чтобы воркер по `SIGTERM` / `SIGINT` дописывал
  текущий батч, а не погибал посреди него

## Установка

```bash
composer require rasuvaeff/yii3-outbox-clickhouse
```

## Использование

### Экспортёр

```php
use Rasuvaeff\ClickHouseToolkit\ClickHouseClientFactory;
use Rasuvaeff\ClickHouseToolkit\ClickHouseConfig;
use Rasuvaeff\Yii3OutboxClickHouse\ClickHouseOutboxExporter;
use Rasuvaeff\Yii3OutboxClickHouse\DefaultClickHouseWriterFactory;
use Rasuvaeff\Yii3OutboxClickHouse\MapClickHouseMessageRouter;
use Rasuvaeff\Outbox\RetryPolicy;

$router = new MapClickHouseMessageRouter(routes: [
    'ab.exposure' => [
        'table' => 'ab_exposures',
        'columns' => ['event_id', 'experiment', 'variant', 'subject_id'],
    ],
]);

$exporter = new ClickHouseOutboxExporter(
    storage: $storage,            // an outbox StorageInterface (e.g. yii3-outbox-db, outbox-pdo)
    router: $router,
    retryPolicy: new RetryPolicy(maxAttempts: 5, delaySeconds: 30),
    clock: $clock,
    writerFactory: new DefaultClickHouseWriterFactory(
        clientFactory: new ClickHouseClientFactory(new ClickHouseConfig(host: 'clickhouse')),
        batchSize: 1000,
    ),
);

$result = $exporter->export();   // one batch
```

### Запуск воркера

Запустите цикл через встроенную console-команду (зарегистрированную для
`yiisoft/yii-console`, также работает в чистой Symfony Console):

```bash
./yii outbox:clickhouse:export                 # бесконечно
./yii outbox:clickhouse:export --once          # один батч (например, из cron)
./yii outbox:clickhouse:export --max-iterations=100
./yii outbox:clickhouse:export --once --fail-on-error   # cron, который обязан заметить
```

`--max-iterations` принимает только неотрицательные целые не больше
`PHP_INT_MAX`, `0` означает «без ограничения»; всё остальное завершается
`Command::INVALID`, а не приводится к числу. Проверка выполняется до `--once`,
поэтому некорректное значение не проскочит как успешный одиночный батч.

**Код выхода.** Команда завершается с `0` независимо от того, что сообщили
батчи, — crontab сохраняет прежнее поведение. С `--fail-on-error` прогон, в
котором *любой* батч пометил сообщение `Failed`, завершается с `1` — cron или
таймер systemd отличат плохой прогон. Ретраи, назначенные из-за недоступности
ClickHouse, не считаются: это штатный ход вещей.

**Остановка.** `SIGTERM` и `SIGINT` завершают цикл *после текущего батча*,
если загружен `ext-pcntl`: батч в работе дописывается и подтверждается, пауза
между батчами обрывается, команда выходит с `0` и строкой `Stopped on signal
after the current batch`. Без расширения сигнал убивает процесс, как раньше,
и батч в работе ждёт stale-claim-восстановления хранилища. И Kubernetes, и
systemd сначала шлют `SIGTERM`.

Или управляйте framework-агностичным `ClickHouseOutboxExportRunner` сами:

```php
use Rasuvaeff\Yii3OutboxClickHouse\ClickHouseOutboxExportRunner;

$runner = new ClickHouseOutboxExportRunner($exporter, idleSleepSeconds: 5, busySleepSeconds: 1);
$runner->run(
    static fn (int $iteration): bool => true,                 // условие продолжения
    static fn (int $seconds): mixed => sleep($seconds),       // сон, только между батчами
    static fn (ClickHouseExportResult $batch): mixed => null, // опционально: каждый батч по завершении
);
```

Сон происходит *между* батчами — никогда после того, за которым условие
продолжения отказалось следовать, — так что цикл, ограниченный одной
итерацией, экспортирует один раз и сразу возвращается.

### Маршрутизация

`MapClickHouseMessageRouter` отображает `type => [table, columns]`. Каждая строка
строится из декодированного JSON-payload'а в порядке колонок; настроенная колонка
`event_id` (имя по умолчанию `event_id`) заполняется из id сообщения, а не из
payload'а.

### Идемпотентность (at-least-once)

Доставка outbox — at-least-once: retry после частичной неудачи может вставить
строку дважды. Сделайте целевую таблицу `ReplacingMergeTree`, упорядоченной по id
события, чтобы дубликаты схлопывались при merge:

```sql
CREATE TABLE ab_exposures (
    event_id   String,
    experiment String,
    variant    String,
    subject_id String,
    ts         DateTime DEFAULT now()
) ENGINE = ReplacingMergeTree ORDER BY event_id;
```

**Инъецируемый id события — якорь, на котором это держится.** Каждый путь
повтора вставляет те же строки снова — недоступность ClickHouse, а с 1.6.0 и
группа, чьи строки дошли до ClickHouse, но подтверждение в хранилище outbox
не удалось, — и вторая вставка безвредна только потому, что строка несёт
значение, по которому схлопывает `ORDER BY` таблицы. Отключение инъекции
(`'eventIdColumn' => null`) убирает этот якорь: повтор даёт дубль, который
ничем не сольётся. Отключайте только тогда, когда payload несёт собственный
стабильный id, и делайте *эту* колонку `ORDER BY` целевой таблицы.

| Сбой | Решение | Эффект |
|---|---|---|
| Неизвестный тип / некорректный payload / отсутствие поля (`ClickHouseRouteException`) | терминальный | `markFailed` |
| ClickHouse недоступен / транспортная ошибка (`ClickHouseWriteException`) | повторяемый | `save`, остаётся `Pending`, ретраится по `RetryPolicy` |
| Повторяемый сбой при исчерпанных попытках (`attempts >= maxAttempts`) | терминальный | `markFailed` |

RetryPolicy — это потолок, а не решающий: повторяемый вердикт на сообщении,
потратившем последнюю попытку, становится терминальным, а заклеймленное
сообщение с уже исчерпанными попытками помечается `Failed` сразу. Без этого
потолка авария длиннее `maxAttempts x delaySeconds` оставляла бы весь backlog
навсегда в `Pending` — переклеймленным и пропущенным на каждом прогоне, и алерт
по `Failed` не увидел бы ничего.

`FailureDecision` и `FailureDeciderInterface` — точка расширения за этой
таблицей: реализуйте интерфейс, чтобы классифицировать свои исключения, и
передайте его экспортёру (контейнер по умолчанию биндит `DefaultFailureDecider`).
Ограничение по попыткам применяется к любому вердикту вашего decider'а.

**Единственное, что `export()` не поглощает, — сбой хранилища.** Бросивший
`markFailed()`, `release()` или подтверждение — упала OLTP-база, а не ClickHouse —
вылетает из `export()`, но только после того, как каждое сообщение, которое
батч забрал и ещё не разрешил, освобождено: возвращено в `Pending`
(с потраченной попыткой, если запись уже произошла) или помечено `Failed`,
если попыток не осталось. Это контракт, который держит `Processor` из
ядра, и экспортёр держит его тоже — инцидент с хранилищем не
оставляет полбатча в `Processing` для человека с raw SQL. Группа, чьи строки
дошли до ClickHouse, но подтверждение не удалось, возвращается в `Pending` и
будет записана снова — at-least-once, дедупликация по id события.

Освобождение — best-effort: ему нужно то самое хранилище, которое только что
упало. Сообщение, которое освободить не удалось, логируется (`Failed to
release a claimed ClickHouse outbox message`) и остаётся `Processing`, пока
его не сдвинет `releaseStaleClaims()` из `yii3-outbox-db` — держите его по
расписанию. Исключение, которое получает вызывающий, — всегда то, что
прервало батч, а не поднятое в реакции на него.

`export()` никогда не бросает исключения при аварии ClickHouse.
`ClickHouseExportResult` сообщает `published` / `retryScheduled` /
`terminalFailed` / `skipped` и подробности по каждой группе. Если вызывающему
нужно ловимое доменное исключение — `exportOrFail()` оборачивает неудачный батч в
`Exception\ClickHouseExportException` и несёт в себе объект результата.
`exportOrFail()` бросает на **любом** неудачном сообщении, включая
запланированный ретрай, — временная авария ClickHouse его тоже поднимает. На
`skipped` он не бросает: эти сообщения ещё выжидают свой backoff, попытки по ним
не было, поэтому они остаются неопубликованными, но неудачей не считаются. Если
будить дежурного нужно только на невосстановимых сообщениях, проверяйте
`ClickHouseExportResult::hasTerminalFailures()`.

### Сообщения в backoff не захватываются

Экспортёр захватывает через `claimReady()`, поэтому сообщение, у которого не
истекла задержка повтора, из таблицы вообще не забирается. Иначе захватывались
бы любые `Pending`-строки обслуживаемых типов, а неготовые тут же писались бы
обратно: две записи на каждое отложенное сообщение за прогон, и каждое занимало
бы слот в `fetchLimit`, который мог достаться готовому, — задержка экспорта
росла бы вместе с очередью повторов.

Следствие, о котором стоит знать до настройки алертов: `ClickHouseExportResult::$skipped`
равен `0`, пока хранилище не выдаст сообщение раньше срока, потому что
сообщения, которые он считает, не захватываются. Это никогда не была глубина
очереди. Чтобы знать, сколько сообщений ждёт, считайте `Pending`-строки со
свежим `last_attempt_at`.

### Потерянный захват ничего не меняет

Любой исход, кроме подтверждения, идёт через `release()` или `markFailed()`
хранилища, и оба отклоняются, когда захват потерян: cron освободил его как
устаревший и сообщение забрал другой воркер, либо приложение удалило строку,
пока батч был в работе. Тогда экспортёр пишет предупреждение
(`ClickHouse outbox message claim was lost before its outcome was recorded`,
с `messageId`, `type`, `attempts` и отклонённой записью `write`) и идёт дальше.
Счётчики результата по-прежнему сообщают, что решил этот батч. Удалённая строка
не записывается обратно, а сообщение, опубликованное другим воркером, не
возвращается в `Pending` и не становится `Failed`.

### Группа подтверждается одним statement'ом

Успешная группа подтверждается одним вызовом `markPublishedBatch()` — с
`rasuvaeff/yii3-outbox-db` это один statement на группу из тысячи сообщений, а
не тысяча. Подтверждение не привязано к захвату: строки уже в ClickHouse,
поэтому оно проходит, кто бы ни держал строку outbox к этому моменту.

Остаётся ли подтверждённая строка в таблице как `Published` или удаляется —
настройка хранилища, а не экспортёра: `yii3-outbox-db` даёт
`deletePublished: true` (params `delete_published`), при котором в outbox
лежат только `Pending`/`Processing`/`Failed` и cron-очистка не нужна.
Отправленное тогда наблюдается в ClickHouse — колонка `event_id` и есть id
outbox-строки. At-least-once не меняется в обоих режимах: падение между insert
и подтверждением оставляет группу в `Processing`, освобождение зависших
claim'ов возвращает её в `Pending`, а `ReplacingMergeTree` схлопывает
повторный insert.

`ClickHouseExportGroupResult::$published` — число сообщений, записанных в
ClickHouse, независимо от того, что затронуло подтверждение.

### Yii3 DI

`config/di.php` биндит экспортёр, роутер, декодер, failure-decider и фабрику
writer'ов. Он **не** биндит `StorageInterface` — им владеет storage-backend
(`yii3-outbox-db`) или приложение.

**`ClickHouseConfig` он тоже не биндит, а вы обязаны.** Фабрика writer'ов
строится из автовайренного `ClickHouseClientFactory`, чей `ClickHouseConfig`
имеет дефолт на каждый аргумент конструктора (`127.0.0.1`, база `default`,
пользователь `default`, пустой пароль). Без биндинга в приложении контейнер
молча соберёт клиент на localhost, и воркер будет бесконечно ретраить его
вместо ошибки конфигурации. Либо поставьте `rasuvaeff/yii3-clickhouse-toolkit`,
который биндит `ClickHouseConfig` из своих params, либо забиндите сами:

```php
// config/common/di.php
use Rasuvaeff\ClickHouseToolkit\ClickHouseConfig;

return [
    ClickHouseConfig::class => static fn (): ClickHouseConfig => new ClickHouseConfig(
        host: 'clickhouse',
        database: 'analytics',
        username: 'exporter',
        password: getenv('CLICKHOUSE_PASSWORD') ?: '',
    ),
];
```
 Маршруты настраиваются в params — **по
умолчанию карта пустая, и `MapClickHouseMessageRouter` её отвергает**. Это
сделано намеренно: пустая карта не обслуживает ни одного типа, но пустой
`handledTypes()` означает для `claimReady()` «все типы», поэтому экспортёр вычерпал
бы весь outbox — включая сообщения других консюмеров — и терминально завалил бы
каждое из них за отсутствие маршрута. Настройте маршруты до запуска
`outbox:clickhouse:export`:

```php
// config/params.php
'rasuvaeff/yii3-outbox-clickhouse' => [
    'batchSize' => 1000,
    'fetchLimit' => 1000,
    'eventIdColumn' => 'event_id',   // null: брать колонку из payload, как любую другую —
                                     // только если эта колонка payload и есть ключ дедупа таблицы
    'routes' => ['ab.exposure' => ['table' => 'ab_exposures', 'columns' => ['event_id', 'experiment']]],
    'retry' => ['maxAttempts' => 5, 'delaySeconds' => 30],
],
```

## Безопасность

- Идентификаторы таблиц/колонок и значения проходят через `clickhouse-toolkit`
  (параметризованные вставки, валидация идентификаторов).
- Payload'ы могут содержать PII; их удержание — ответственность дизайнера
  таблицы/схемы.
- Учётные данные ClickHouse хранятся в `ClickHouseConfig`, никогда в payload'ах.

## Примеры

См. [`examples/`](examples/).

## Разработка

```bash
make build
```

## Лицензия

BSD-3-Clause. См. [LICENSE.md](LICENSE.md).
