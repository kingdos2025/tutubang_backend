<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('wallet_accounts')) {
            Schema::table('wallet_accounts', function (Blueprint $table): void {
                if (! Schema::hasColumn('wallet_accounts', 'billing_debt')) {
                    $table->unsignedBigInteger('billing_debt')->default(0)->after('locked_coins');
                }
            });
        }

        if (Schema::hasTable('ai_billing_records')) {
            Schema::table('ai_billing_records', function (Blueprint $table): void {
                if (! Schema::hasColumn('ai_billing_records', 'held_credit_points')) {
                    $table->unsignedBigInteger('held_credit_points')->default(0)->after('held_diamonds');
                }
                if (! Schema::hasColumn('ai_billing_records', 'overdraft_points')) {
                    $table->unsignedBigInteger('overdraft_points')->default(0)->after('uncovered_points');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('ai_billing_records')) {
            Schema::table('ai_billing_records', function (Blueprint $table): void {
                $columns = array_values(array_filter(
                    ['held_credit_points', 'overdraft_points'],
                    fn (string $column): bool => Schema::hasColumn('ai_billing_records', $column),
                ));
                if ($columns) {
                    $table->dropColumn($columns);
                }
            });
        }

        if (Schema::hasTable('wallet_accounts') && Schema::hasColumn('wallet_accounts', 'billing_debt')) {
            Schema::table('wallet_accounts', function (Blueprint $table): void {
                $table->dropColumn('billing_debt');
            });
        }
    }
};
