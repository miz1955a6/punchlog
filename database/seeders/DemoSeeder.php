<?php

namespace Database\Seeders;

use App\Domain\Attendance\BusinessDays;
use App\Enums\CorrectionRequestStatus;
use App\Enums\PunchType;
use App\Enums\Role;
use App\Models\Assignment;
use App\Models\Closing;
use App\Models\CorrectionRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * 動作確認・スクリーンショット用のデモデータ。
 *
 * 空の画面では設計意図が伝わらないため、各画面が意味のある状態になるように作る:
 * 勤務中の社員・未退勤・打刻漏れ・残業上限接近・精算幅つきの常駐アサイン・
 * 承認待ちの修正申請・締め済みの前月。
 *
 * 打刻は punched_at を UTC、work_date を JST の勤務日として入れる (ADR-0005)。
 * 空の DB に対して実行すること (固定のメールアドレスで社員を作る)。
 */
class DemoSeeder extends Seeder
{
    use WithoutModelEvents;

    private const PASSWORD = 'password';

    /** 打刻漏れにする営業日 (当月の営業日リストの添字) */
    private const MISSING_DAY_INDEXES = [3, 4, 9];

    /** @var array<int, array<string, mixed>> */
    private array $punches = [];

    private CarbonImmutable $hiredOn;

    public function run(): void
    {
        if (User::query()->exists()) {
            $this->command->warn('既存ユーザーがあるためデモデータの投入をスキップしました (migrate:fresh --seed を使ってください)。');

            return;
        }

        $timezone = (string) config('attendance.timezone');
        $today = CarbonImmutable::now($timezone)->toDateString();
        $thisMonth = substr($today, 0, 7);
        $lastMonth = CarbonImmutable::parse("{$thisMonth}-01")->subMonth()->format('Y-m');

        // 入社日 (created_at) より前の営業日は打刻漏れの対象外 (ADR-0008)。
        // 全員を前月頭の入社として、当月の漏れが見えるようにする
        $this->hiredOn = CarbonImmutable::parse("{$lastMonth}-01", $timezone)->utc();

        $admin = $this->user('佐藤 健一', 'admin@punchlog.test', Role::Admin);
        $manager = $this->user('鈴木 美咲', 'manager@punchlog.test', Role::Manager);
        $tanaka = $this->user('田中 大輔', 'employee@punchlog.test', Role::Employee, $manager);
        $takahashi = $this->user('高橋 彩', 'aya@punchlog.test', Role::Employee, $manager);
        $ito = $this->user('伊藤 翔', 'sho@punchlog.test', Role::Employee, $manager);
        $watanabe = $this->user('渡辺 結衣', 'yui@punchlog.test', Role::Employee, $manager);
        $nakamura = $this->user('中村 涼', 'ryo@punchlog.test', Role::Employee, $manager);

        // 常駐 (SES) の社員。精算幅つきのアサインが請求ビュー (F-11) を駆動する
        $this->assignment($tanaka, 'テック商事', "{$lastMonth}-01");
        $this->assignment($takahashi, 'グローバル物流', "{$lastMonth}-01");

        $elapsed = BusinessDays::elapsedInMonth($thisMonth, $today);
        // 未退勤 (締めのブロッカー) と、承認済み修正申請の対象日
        $staleDay = $elapsed[count($elapsed) - 2] ?? null;
        $correctedDay = $elapsed[count($elapsed) - 5] ?? null;
        $missingDays = $this->missingDays($thisMonth, $today);

        foreach ([$lastMonth, $thisMonth] as $month) {
            foreach (BusinessDays::inMonth($month) as $date) {
                if ($date >= $today) {
                    continue;
                }

                // 管理者・上長も打刻する (打刻漏れアラートを渡辺だけに絞る)
                $this->workday($admin, $date, '09:00', '18:00', 'office');
                $this->workday($manager, $date, '09:00', '18:45', 'office');

                // 常駐: 定時中心。修正申請が承認された日だけ 20:00 まで
                $this->workday($tanaka, $date, '09:00', $date === $correctedDay ? '20:00' : '18:15', 'client');
                // 高橋は稼働が少なく、精算幅の下限を割る見込みになる (F-11 の見どころ)
                $this->workday($takahashi, $date, '10:00', '17:00', 'client');

                // 社内: 残業が多く 36協定の上限に近づく
                $this->workday($ito, $date, '09:00', '21:30', 'remote');

                // 打刻漏れ: 当月の数日が抜けている
                if (! in_array($date, $missingDays, true)) {
                    $this->workday($watanabe, $date, '08:45', '17:45', 'office');
                }

                // 未退勤: 退勤打刻だけが落ちている日がある
                $this->workday($nakamura, $date, '09:15', $date === $staleDay ? null : '18:00', 'office');
            }
        }

        // 今日は全員が勤務中 (退勤打刻なし)。営業日ループの外に出しているのは、
        // 土日・祝日にシードしても打刻画面が「勤務中」になるようにするため
        foreach ([$admin, $manager, $tanaka, $takahashi, $ito, $watanabe, $nakamura] as $member) {
            $this->workingNow($member, $today);
        }

        $this->flushPunches();

        $this->pendingCorrection($watanabe, $missingDays[0] ?? null, $timezone);
        $this->approvedCorrection($tanaka, $manager, $correctedDay, $timezone);

        Closing::query()->create([
            'year_month' => $lastMonth,
            'closed_at' => now(),
            'closed_by' => $admin->id,
        ]);
    }

    private function user(string $name, string $email, Role $role, ?User $manager = null): User
    {
        return User::query()->create([
            'name' => $name,
            'email' => $email,
            'email_verified_at' => now(),
            'password' => Hash::make(self::PASSWORD),
            'role' => $role,
            'manager_id' => $manager?->id,
            'created_at' => $this->hiredOn,
            'updated_at' => $this->hiredOn,
        ]);
    }

    private function assignment(User $user, string $clientName, string $startsOn): void
    {
        Assignment::query()->create([
            'user_id' => $user->id,
            'client_name' => $clientName,
            'starts_on' => $startsOn,
            'ends_on' => null,
            'settlement_min_hours' => 140,
            'settlement_max_hours' => 180,
        ]);
    }

    /**
     * @return array<int, string>
     */
    private function missingDays(string $month, string $today): array
    {
        $elapsed = BusinessDays::elapsedInMonth($month, $today);

        return array_values(array_filter(
            array_map(fn (int $index) => $elapsed[$index] ?? null, self::MISSING_DAY_INDEXES),
        ));
    }

    /**
     * 今日の「勤務中」の打刻。現在時刻より後の打刻は作らない。
     * 未来の打刻を入れると、その日に退勤を押したときに休憩が退勤より後になり、
     * 集計が「休憩の整合性なし」= 未退勤扱いになって締めのブロッカーになる。
     */
    private function workingNow(User $user, string $date): void
    {
        $timezone = (string) config('attendance.timezone');
        $now = CarbonImmutable::now($timezone);

        $clockIn = CarbonImmutable::parse("{$date} 09:00", $timezone);
        if ($clockIn->gt($now)) {
            $clockIn = $now; // 早朝にシードした場合は「たった今出勤」にする
        }

        $this->punch($user, $date, PunchType::ClockIn, $clockIn, 'office');

        foreach ([[PunchType::BreakStart, '12:00'], [PunchType::BreakEnd, '13:00']] as [$type, $time]) {
            $at = CarbonImmutable::parse("{$date} {$time}", $timezone);
            if ($at->gt($now)) {
                return;
            }

            $this->punch($user, $date, $type, $at, 'office');
        }
    }

    /**
     * 1勤務日分の打刻を積む。退勤時刻が出勤以前なら日跨ぎとして翌日にする。
     */
    private function workday(User $user, string $date, string $in, ?string $out, string $location): void
    {
        $timezone = (string) config('attendance.timezone');
        $clockIn = CarbonImmutable::parse("{$date} {$in}", $timezone);

        $this->punch($user, $date, PunchType::ClockIn, $clockIn, $location);
        $this->punch($user, $date, PunchType::BreakStart, $clockIn->setTime(12, 0), $location);
        $this->punch($user, $date, PunchType::BreakEnd, $clockIn->setTime(13, 0), $location);

        if ($out === null) {
            return;
        }

        $clockOut = CarbonImmutable::parse("{$date} {$out}", $timezone);
        if ($clockOut->lte($clockIn)) {
            $clockOut = $clockOut->addDay();
        }

        $this->punch($user, $date, PunchType::ClockOut, $clockOut, $location);
    }

    private function punch(User $user, string $workDate, PunchType $type, CarbonImmutable $at, string $location): void
    {
        $utc = $at->utc()->format('Y-m-d H:i:s');

        $this->punches[] = [
            'user_id' => $user->id,
            'type' => $type->value,
            'punched_at' => $utc,
            'work_date' => $workDate,
            'source' => 'web',
            'work_location' => $location,
            'created_at' => $utc,
            'updated_at' => $utc,
        ];
    }

    private function flushPunches(): void
    {
        foreach (array_chunk($this->punches, 500) as $chunk) {
            DB::table('punches')->insert($chunk);
        }

        $this->punches = [];
    }

    private function pendingCorrection(User $user, ?string $date, string $timezone): void
    {
        if ($date === null) {
            return;
        }

        CorrectionRequest::query()->create([
            'user_id' => $user->id,
            'work_date' => $date,
            'before_punches' => [],
            'after_punches' => $this->punchPayload($date, '09:00', '18:00', 'office', $timezone),
            'reason' => '客先で打刻を忘れました。入退館記録では 9:00 入館・18:00 退館です。',
            'status' => CorrectionRequestStatus::Pending,
        ]);
    }

    private function approvedCorrection(User $user, User $manager, ?string $date, string $timezone): void
    {
        if ($date === null) {
            return;
        }

        CorrectionRequest::query()->create([
            'user_id' => $user->id,
            'work_date' => $date,
            'before_punches' => $this->punchPayload($date, '09:00', '18:15', 'client', $timezone),
            'after_punches' => $this->punchPayload($date, '09:00', '20:00', 'client', $timezone),
            'reason' => '障害対応で 20:00 まで作業しましたが、退勤打刻が定時のままでした。',
            'status' => CorrectionRequestStatus::Approved,
            'reviewed_by' => $manager->id,
            'reviewed_at' => now(),
            'review_comment' => '作業ログと一致することを確認しました。',
        ]);
    }

    /**
     * 申請の打刻スナップショット。punched_at は JST の 'Y-m-d H:i' で持つ
     * (CorrectionRequestService::snapshot と同じ形式)。UTC の ISO8601 で入れると
     * 承認画面に 9 時間ずれた時刻が出る。
     *
     * @return array<int, array{type: string, punched_at: string, work_location: string}>
     */
    private function punchPayload(string $date, string $in, string $out, string $location, string $timezone): array
    {
        return [
            [
                'type' => PunchType::ClockIn->value,
                'punched_at' => CarbonImmutable::parse("{$date} {$in}", $timezone)->format('Y-m-d H:i'),
                'work_location' => $location,
            ],
            [
                'type' => PunchType::ClockOut->value,
                'punched_at' => CarbonImmutable::parse("{$date} {$out}", $timezone)->format('Y-m-d H:i'),
                'work_location' => $location,
            ],
        ];
    }
}
