<?php


namespace App\Jobs;

use App\Models\StatUser;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class StatUserJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected array $data;
    protected array $server;
    protected string $protocol;
    protected string $recordType;

    private const BATCH_SIZE = 100;
    private array $pendingRows = [];

    public $tries = 3;
    public $timeout = 120;
    public $maxExceptions = 3;

    /**
     * Calculate the number of seconds to wait before retrying the job.
     */
    public function backoff(): array
    {
        return [1, 5, 10];
    }

    /**
     * Create a new job instance.
     */
    public function __construct(array $server, array $data, string $protocol, string $recordType = 'd')
    {
        $this->onQueue('stat');
        $this->data = $data;
        $this->server = $server;
        $this->protocol = $protocol;
        $this->recordType = $recordType;
    }

    public function handle(): void
    {
        $recordAt = $this->recordType === 'm'
            ? strtotime(date('Y-m-01'))
            : strtotime(date('Y-m-d'));

        // All reports must acquire account locks in the same order.
        ksort($this->data, SORT_NUMERIC);

        DB::transaction(function () use ($recordAt) {
            // Lock only existing accounts, in primary-key order. Hold these shared locks
            // through the increments so account deletion cannot leave orphan statistics.
            foreach (array_chunk($this->data, self::BATCH_SIZE, true) as $chunk) {
                // Canonicalize numeric keys before SQL matching (e.g. a zero-padded ID).
                $reports = [];
                foreach ($chunk as $uid => $traffic) {
                    if (ctype_digit((string) $uid)) {
                        $reports[(int) $uid][] = $traffic;
                    }
                }
                $ids = User::query()->whereIn('id', array_keys($reports))
                    ->orderBy('id')->sharedLock()->toBase()->pluck('id');
                try {
                    foreach ($ids as $uid) {
                        foreach ($reports[$uid] as $traffic) {
                            $this->processUserStat($uid, $traffic, $recordAt);
                        }
                    }
                    if ($this->pendingRows) {
                        StatUser::upsert(
                            $this->pendingRows,
                            ['user_id', 'server_rate', 'record_at', 'record_type'],
                            [
                                'u' => DB::raw('u + VALUES(u)'),
                                'd' => DB::raw('d + VALUES(d)'),
                                'updated_at' => time(),
                            ]
                        );
                    }
                } catch (\Exception $e) {
                    Log::error('StatUserJob batch failed: ' . $e->getMessage());
                    throw $e;
                } finally {
                    // A retry of the outer transaction must rebuild the batch from scratch.
                    $this->pendingRows = [];
                }
            }
        }, 3);
    }

    protected function processUserStat(int $uid, array $v, int $recordAt): void
    {
        $driver = config('database.default');
        if ($driver === 'sqlite') {
            $this->processUserStatForSqlite($uid, $v, $recordAt);
        } elseif ($driver === 'pgsql') {
            $this->processUserStatForPostgres($uid, $v, $recordAt);
        } else {
            $this->processUserStatForOtherDatabases($uid, $v, $recordAt);
        }
    }

    protected function processUserStatForSqlite(int $uid, array $v, int $recordAt): void
    {
        DB::transaction(function () use ($uid, $v, $recordAt) {
            $existingRecord = StatUser::where([
                'user_id' => $uid,
                'server_rate' => $this->server['rate'],
                'record_at' => $recordAt,
                'record_type' => $this->recordType,
            ])->first();

            if ($existingRecord) {
                $existingRecord->update([
                    'u' => $existingRecord->u + ($v[0] * $this->server['rate']),
                    'd' => $existingRecord->d + ($v[1] * $this->server['rate']),
                    'updated_at' => time(),
                ]);
            } else {
                StatUser::create([
                    'user_id' => $uid,
                    'server_rate' => $this->server['rate'],
                    'record_at' => $recordAt,
                    'record_type' => $this->recordType,
                    'u' => ($v[0] * $this->server['rate']),
                    'd' => ($v[1] * $this->server['rate']),
                    'created_at' => time(),
                    'updated_at' => time(),
                ]);
            }
        }, 3);
    }

    protected function processUserStatForOtherDatabases(int $uid, array $v, int $recordAt): void
    {
        $this->pendingRows[] = [
            'user_id' => $uid,
            'server_rate' => $this->server['rate'],
            'record_at' => $recordAt,
            'record_type' => $this->recordType,
            'u' => $v[0] * $this->server['rate'],
            'd' => $v[1] * $this->server['rate'],
            'created_at' => time(),
            'updated_at' => time(),
        ];
    }

    /**
     * PostgreSQL upsert with arithmetic increments using ON CONFLICT ... DO UPDATE
     */
    protected function processUserStatForPostgres(int $uid, array $v, int $recordAt): void
    {
        $table = (new StatUser())->getTable();
        $now = time();
        $u = ($v[0] * $this->server['rate']);
        $d = ($v[1] * $this->server['rate']);

        $sql = "INSERT INTO {$table} (user_id, server_rate, record_at, record_type, u, d, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ON CONFLICT (user_id, server_rate, record_at)
                DO UPDATE SET
                    u = {$table}.u + EXCLUDED.u,
                    d = {$table}.d + EXCLUDED.d,
                    updated_at = EXCLUDED.updated_at";

        DB::statement($sql, [
            $uid,
            $this->server['rate'],
            $recordAt,
            $this->recordType,
            $u,
            $d,
            $now,
            $now,
        ]);
    }
}
