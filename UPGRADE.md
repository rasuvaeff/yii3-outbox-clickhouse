# Upgrade guide

## 2.0 → 2.1

The core is now `rasuvaeff/outbox` ^1.0. The storages released before it
require the 0.x core, so raise yours in the same command:

```bash
composer require -W rasuvaeff/yii3-outbox-clickhouse:^2.1 rasuvaeff/outbox:^1.0 rasuvaeff/yii3-outbox-db:^4.0
```

With the PDO storage, take `rasuvaeff/outbox-pdo:^0.2` instead of
`rasuvaeff/yii3-outbox-db`. A storage of your own has to follow the new
`claimReady()` — see UPGRADE.md of the core. Nothing changes in this package's
own classes or configuration.

## 1.7 → 2.0

### Replace the core package

```bash
composer remove rasuvaeff/yii3-outbox
composer require rasuvaeff/outbox:^0.1 rasuvaeff/yii3-outbox-clickhouse:^2.0
```

With the database storage, take `rasuvaeff/yii3-outbox-db:^3.0` in the same
step: the old and the new core cannot be installed together.

Rename the namespace `Rasuvaeff\Yii3Outbox\` to `Rasuvaeff\Outbox\` in your
code. The namespace of this package, its configuration keys and its console
command are unchanged, so a custom `ClickHouseWriterFactoryInterface`,
`ClickHousePayloadDecoderInterface`, router or failure decider needs only the
renamed imports.

### A custom storage

The exporter calls `claimReady()`, `release()`, `markFailed()` and
`markPublishedBatch()`. A storage written for `rasuvaeff/yii3-outbox` has to
implement the new `StorageInterface`; `rasuvaeff/outbox-testing` checks it.

### Alerts

A new warning, `ClickHouse outbox message claim was lost before its outcome was
recorded`, means the stale-claim release took a batch that was still running.
An occasional one is harmless. A steady stream means the release threshold is
shorter than a batch takes.
