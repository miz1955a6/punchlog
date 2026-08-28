<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // DemoSeeder は固定パスワードの社員を作る。デプロイ時の `db:seed` や
        // `migrate --seed` で本番にデモ管理者が生えないよう環境で止める。
        if (! app()->environment('local', 'testing')) {
            $this->command->warn('デモデータは local / testing でのみ投入します。');

            return;
        }

        $this->call(DemoSeeder::class);
    }
}
