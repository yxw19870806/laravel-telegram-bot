<?php


namespace PhpTelegramBot\Laravel\Console\Commands;


use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Longman\TelegramBot\Entities\Update;
use Longman\TelegramBot\Exception\TelegramException;
use Longman\TelegramBot\Telegram;
use PhpTelegramBot\Laravel\TelegramServiceProvider;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Throwable;

class TelegramFetchCommand extends Command implements SignalableCommandInterface
{
    /**
     * 连续失败到该次数（配合退避约 3 分钟）就退出，把重启交给 supervisor 之类的进程管理器
     */
    protected const MaxConsecutiveFailures = 10;

    protected $signature = 'telegram:fetch
                            {--a|all-update-types : Explicitly allow all updates (including "chat_member")}
                            {--allowed-updates= : Define allowed updates (comma-seperated)}';

    protected $description = 'Fetches Telegram updates periodically';

    protected bool $shallExit = false;

    protected ?int $childPid = null;

    public function handle(Telegram $bot)
    {
        $this->callSilent('telegram:delete-webhook');

        $options = [
            'timeout' => 30
        ];

        // allowed_updates
        if ($this->option('all-update-types')) {
            $options['allowed_updates'] = Update::getUpdateTypes();
        } elseif ($allowedUpdates = $this->option('allowed-updates')) {
            $options['allowed_updates'] = Str::of($allowedUpdates)->explode(',');
        }

        $this->info("Start fetching updates...\n<comment>(Exit with Ctrl + C)</comment>");

        if ($this->childPid = pcntl_fork()) {
            // Parent process

            while (true) {

                if ($this->shallExit) {
                    exec('kill -9 ' . $this->childPid);
                    break;
                }

                // 没有 sleep 的话这里会满载一个 CPU 核
                usleep(200000);

            }

        } else {
            // Child process
            $this->fetchUpdates($bot, $options);
        }
    }

    /**
     * 轮询主循环。
     *
     * 不能再用 rescue() 包住 handleGetUpdates()：连接被 MySQL 的 wait_timeout / 数据库重启断掉后，
     * 每轮都会抛 2006 并被 rescue 吞掉，而 core 里的 Longman\TelegramBot\DB::$pdo 是静态属性、没人重建，
     * 于是会无限刷同一条错误、进程也永不退出，supervisor 之类的 autorestart 永远触发不了。
     */
    protected function fetchUpdates(Telegram $bot, array $options): void
    {
        $failures = 0;

        while (true) {
            try {
                $response = $bot->handleGetUpdates($options);

                $failures = 0;

                if ($response !== null && ! $response->isOk()) {
                    $this->error($response->getDescription());
                }
            } catch (TelegramException $e) {
                // 断线且已换好连接：不告警，直接继续轮询
                if ($this->isDatabaseLost($e) && $this->reconnectMySql($bot)) {
                    $failures = 0;
                    $this->warn('MySQL connection lost, reconnected');
                    Log::warning('Telegram bot reconnected to MySQL', ['message' => $e->getMessage()]);
                    continue;
                }

                // 重连失败或其它错误：退避重试，长时间恢复不了再退出，让进程管理器拉起干净进程
                if (++$failures >= static::MaxConsecutiveFailures) {
                    throw $e;
                }

                $this->warn("getUpdates failed ({$failures}), retry later: {$e->getMessage()}");
                sleep(min($failures * 5, 30));
            }
        }
    }

    /**
     * core 把外部 PDO 存在 DB::$pdo 这个静态属性里，Laravel 自己的自动重连管不到它，
     * 必须换掉 Laravel 的连接再把新 PDO 灌回去（enableExternalMySql() 内部即 DB::externalInitialize()）。
     */
    protected function reconnectMySql(Telegram $bot): bool
    {
        try {
            // purge 会停掉连接并移出缓存，之后 connection() 才会真正新建
            app('db')->purge('mysql');
            $bot->enableExternalMySql(app('db')->connection('mysql')->getPdo(), TelegramServiceProvider::MYSQL_TABLE_PREFIX);

            return true;
        } catch (Throwable $e) {
            // 用 warning 而不是 error：真恢复不了最后会走 throw 退出，只告警一次而不是每轮都告警
            Log::warning('Telegram bot reconnect to MySQL failed', ['message' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * 断线判断参考 Illuminate\Database\DetectsLostConnections（该 trait 的方法无法直接复用）。
     */
    protected function isDatabaseLost(TelegramException $e): bool
    {
        foreach (['2006', '2002', '2013', 'gone away', 'Lost connection', 'Broken pipe'] as $lostConnectionMessage) {
            if (str_contains($e->getMessage(), $lostConnectionMessage)) {
                return true;
            }
        }

        return false;
    }

    public function getSubscribedSignals(): array
    {
        return [SIGINT];
    }

    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        $this->shallExit = true;
    }
}
