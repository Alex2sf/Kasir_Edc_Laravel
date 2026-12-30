<?php

namespace Tests\Feature;

use App\Models\CashAccount;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OperationalExpenseTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_operational_expense_reduces_profit(): void
    {
        $this->seed(DatabaseSeeder::class);
        $token = $this->postJson('/api/v1/auth/login', ['username' => 'owner', 'password' => 'owner123'])->assertOk()->json('accessToken');
        $laci = CashAccount::where('code', 'LACI_CASH')->firstOrFail();
        $laci->update(['balance' => 100000]);

        foreach (['OPERATIONAL_EXPENSE' => 15000, 'OPERATIONAL_OUT' => 20000] as $type => $amount) {
            $this->withToken($token)->postJson('/api/v1/cash-accounts/operational', [
                'cashAccountId' => $laci->id,
                'type' => $type,
                'amount' => $amount,
                'description' => 'uji',
            ])->assertCreated();
        }

        $this->assertSame(65000, (int) $laci->fresh()->balance);
        $this->withToken($token)->getJson('/api/v1/dashboard/summary')
            ->assertOk()
            ->assertJsonPath('operationalExpense.today', 15000)
            ->assertJsonPath('operationalExpense.month', 15000);

        $text = $this->withToken($token)->getJson('/api/v1/reports/whatsapp-summary')->assertOk()->getContent();
        $this->assertStringContainsString('Biaya Operasional: Rp 15.000', $text);
        $this->assertStringContainsString('HARI INI: Rp -15.000', $text);

        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($path, $this->withToken($token)->get('/api/v1/reports/export-excel')->assertOk()->getContent());
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($path));
        $xml = $zip->getFromName('xl/worksheets/sheet1.xml').$zip->getFromName('xl/sharedStrings.xml');
        $zip->close();
        unlink($path);
        $this->assertStringContainsString('Biaya Operasional', $xml);
        $this->assertStringContainsString('Profit Setelah Operasional', $xml);
        $this->assertStringContainsString('-15000', $xml);
    }
}
