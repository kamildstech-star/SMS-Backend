<?php

namespace Tests\Feature;

use App\Domain\Access\AccessCatalog;
use App\Domain\Access\Sessions;
use App\Domain\Inventory\InventoryAccess;
use App\Domain\Students\StudentData;
use App\Models\Permission;
use App\Models\School;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PhaseTenInventoryTest extends TestCase
{
    use RefreshDatabase;

    private const ROOT = '/api/v1/inventory';

    private School $school;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'sanctum.stateful' => ['127.0.0.1:5173']]);
        $this->withHeader('Origin', 'http://127.0.0.1:5173');
        // 19:30 UTC = 00:30 the next day in Asia/Karachi.
        $this->travelTo(now('UTC')->setDate(2028, 4, 12)->setTime(19, 30));
        $this->school = AccessCatalog::initialize();
        $this->operator = $this->actor($this->school, 'operator', [InventoryAccess::VIEW, InventoryAccess::MANAGE]);
    }

    public function test_stock_is_derived_from_audited_integer_movements_with_safe_replay_and_reversals(): void
    {
        $this->getJson(self::ROOT.'/items')->assertUnauthorized();
        $this->sign($this->operator);
        $vendor = $this->postJson(self::ROOT.'/vendors', ['name' => 'Fictional stationery supplier', 'code' => 'ven-a'])->assertCreated()->json('data.id');
        $item = $this->postJson(self::ROOT.'/items', ['name' => 'Fictional pencils', 'code' => 'Pen.1', 'unit' => 'Boxes',
            'vendor_id' => $vendor, 'reorder_level' => 4])->assertCreated()->assertJsonPath('data.code', 'PEN.1')
            ->assertJsonPath('data.stock', 0)->json('data.id');
        $this->postJson(self::ROOT.'/items', ['name' => 'Fictional duplicate', 'code' => 'pen.1', 'unit' => 'Boxes'])
            ->assertUnprocessable()->assertJsonValidationErrors('code');
        $move = self::ROOT."/items/{$item}/movements";
        $receipt = ['kind' => 'receipt', 'quantity' => 10, 'vendor_id' => $vendor, 'reason' => 'Fictional received shipment',
            'request_key' => (string) Str::uuid()];
        $receiptId = $this->postJson($move, $receipt)->assertCreated()->assertJsonPath('data.delta', 10)
            ->assertJsonPath('data.recorded_on', '2028-04-13')->assertJsonMissingPath('data.fingerprint')->json('data.id');
        $this->postJson($move, $receipt)->assertOk()->assertJsonPath('data.id', $receiptId);
        $this->postJson($move, array_replace($receipt, ['quantity' => 11]))->assertConflict();
        $issue = ['kind' => 'issue', 'quantity' => 7, 'reason' => 'Fictional distribution to classroom', 'request_key' => (string) Str::uuid()];
        $this->postJson($move, array_replace($issue, ['quantity' => '7']))->assertUnprocessable()->assertJsonValidationErrors('quantity');
        $this->postJson($move, array_replace($issue, ['quantity' => 11]))->assertConflict();
        $issueId = $this->postJson($move, $issue)->assertCreated()->assertJsonPath('data.delta', -7)->json('data.id');
        $this->getJson(self::ROOT.'/items?q=Pen.1')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.0.stock', 3)->assertJsonPath('data.0.vendor_name', 'Fictional stationery supplier');
        $this->patchJson(self::ROOT."/items/{$item}", ['expected_version' => 1, 'is_active' => false])->assertConflict();
        $this->patchJson(self::ROOT."/items/{$item}", ['expected_version' => 1, 'unit' => 'Single pencils'])->assertConflict();

        $reverse = ['kind' => 'reversal', 'reversal_of_id' => $receiptId, 'reason' => 'Fictional correction', 'request_key' => (string) Str::uuid()];
        $this->postJson($move, $reverse)->assertConflict();
        $restore = $this->postJson($move, array_replace($reverse, ['reversal_of_id' => $issueId]))->assertCreated()
            ->assertJsonPath('data.delta', 7)->json('data.id');
        $this->postJson($move, array_replace($reverse, ['reversal_of_id' => $issueId, 'request_key' => (string) Str::uuid()]))->assertConflict();
        $this->postJson($move, array_replace($reverse, ['reversal_of_id' => $restore, 'request_key' => (string) Str::uuid()]))->assertConflict();
        $this->postJson($move, array_replace($reverse, ['request_key' => (string) Str::uuid()]))->assertCreated()->assertJsonPath('data.delta', -10);
        $this->getJson($move)->assertOk()->assertJsonPath('stock', 0)->assertJsonPath('meta.total', 4);
        $this->assertDatabaseHas(InventoryAccess::STOCK, ['id' => $receiptId, 'delta' => 10]);
        $this->assertDatabaseHas(InventoryAccess::STOCK, ['id' => $issueId, 'delta' => -7]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'inventory.stock.reversal', 'subject_id' => $restore]);
        $this->patchJson(self::ROOT."/items/{$item}", ['expected_version' => 1, 'is_active' => false])->assertOk()
            ->assertJsonPath('data.version', 2)->assertJsonPath('data.is_active', false);
        $this->postJson($move, array_replace($receipt, ['request_key' => (string) Str::uuid()]))->assertConflict();
    }

    public function test_asset_holder_history_and_access_boundaries_are_preserved(): void
    {
        $this->sign($this->operator);
        $staff = StudentData::insert('staff', $this->school->id, ['name' => 'Fictional custodian', 'employee_no' => 'FIC-01']);
        $otherSchool = School::query()->create(['name' => 'Fictional other school', 'code' => 'FICTIONAL-OTHER']);
        $otherStaff = StudentData::insert('staff', $otherSchool->id, ['name' => 'Fictional external custodian', 'employee_no' => 'FIC-02']);
        $asset = $this->postJson(self::ROOT.'/assets', ['code' => 'LAB-TV', 'name' => 'Fictional display'])->assertCreated()->json('data.id');
        $path = self::ROOT."/assets/{$asset}";
        $assign = ['action' => 'assign', 'reason' => 'Fictional staff checkout', 'staff_id' => $staff,
            'expected_version' => 1, 'request_key' => (string) Str::uuid()];
        $this->getJson(self::ROOT.'/staff-options?q=FIC-')->assertOk()->assertJsonPath('meta.total', 1);
        $this->postJson($path.'/actions', array_replace($assign, ['staff_id' => $otherStaff]))->assertNotFound();
        $event = $this->postJson($path.'/actions', $assign)->assertCreated()->assertJsonPath('data.to_status', 'assigned')->json('data.id');
        $this->postJson($path.'/actions', $assign)->assertOk()->assertJsonPath('data.id', $event);
        $this->postJson($path.'/actions', array_replace($assign, ['reason' => 'Different payload']))->assertConflict();
        $this->getJson(self::ROOT.'/assets?status=assigned')->assertOk()->assertJsonPath('data.0.staff_id', $staff)
            ->assertJsonPath('data.0.staff_name', 'Fictional custodian');
        $this->postJson($path.'/actions', ['action' => 'retire', 'reason' => 'Fictional retirement', 'expected_version' => 2, 'request_key' => (string) Str::uuid()])
            ->assertConflict();
        $release = ['action' => 'release', 'reason' => 'Fictional return', 'expected_version' => 1, 'request_key' => (string) Str::uuid()];
        $this->postJson($path.'/actions', $release)->assertConflict();
        $this->postJson($path.'/actions', array_replace($release, ['expected_version' => 2]))
            ->assertCreated()->assertJsonPath('data.from_staff_id', $staff)->assertJsonPath('data.to_staff_id', null);
        $this->getJson($path.'/history')->assertOk()->assertJsonPath('meta.total', 3)
            ->assertJsonPath('data.0.from_staff_name', 'Fictional custodian')->assertJsonPath('data.1.id', $event)
            ->assertJsonMissingPath('data.1.fingerprint');

        $this->sign($this->actor($this->school, 'viewer', [InventoryAccess::VIEW]));
        $this->getJson($path.'/history')->assertOk();
        $this->postJson($path.'/actions', $assign)->assertForbidden();

        $this->sign($this->actor($otherSchool, 'outside', [InventoryAccess::VIEW, InventoryAccess::MANAGE]));
        $this->getJson(self::ROOT.'/assets')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson($path.'/history')->assertNotFound();
        $this->patchJson($path, ['expected_version' => 3, 'name' => 'Fictional unrelated edit'])->assertNotFound();

        // The storage boundary independently enforces same-school holder relationships.
        $this->assertDatabaseHas(InventoryAccess::ASSETS, ['id' => $asset, 'school_id' => $this->school->id, 'status' => 'available']);
        $this->assertDatabaseCount(InventoryAccess::HISTORY, 3);
        try {
            DB::transaction(fn () => DB::table(InventoryAccess::ASSETS)->where('id', $asset)->update(['staff_id' => $otherStaff]));
            $this->fail('The composite foreign key must reject a holder from another school.');
        } catch (QueryException) {
            $this->assertDatabaseHas(InventoryAccess::ASSETS, ['id' => $asset, 'staff_id' => null]);
        }
    }

    public function test_category_scoping_stock_report_and_filtered_reversal_history(): void
    {
        $this->sign($this->operator);
        $category = $this->postJson(self::ROOT.'/categories', ['code' => 'TEST-SCI', 'name' => 'Fictional science'])
            ->assertCreated()->json('data.id');
        $this->postJson(self::ROOT.'/categories', ['code' => 'test-sci', 'name' => 'Fictional duplicate'])
            ->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->getJson(self::ROOT.'/categories?status=active&q=science')->assertOk()->assertJsonPath('meta.total', 1);
        $fixtures = [];
        foreach ([['LOW', 2, 4, 'Box'], ['OUT', 0, 3, 'Pack'], ['ADEQUATE', 8, 4, 'Piece']] as [$code, $initial, $reorder, $unit]) {
            $item = $this->postJson(self::ROOT.'/items', ['code' => $code, 'name' => 'Fictional '.$code, 'unit' => $unit,
                'category_id' => $category, 'reorder_level' => $reorder])->assertCreated()
                ->assertJsonPath('data.category_name', 'Fictional science')->json('data.id');
            $fixtures[$code] = $item;
            if ($initial > 0) {
                $this->postJson(self::ROOT."/items/{$item}/movements", ['kind' => 'receipt', 'quantity' => $initial,
                    'reason' => 'Fictional starting balance', 'request_key' => (string) Str::uuid()])->assertCreated();
            }
        }
        $report = self::ROOT.'/reports/stock?category_id='.$category;
        $this->getJson($report.'&stock_state=reorder')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('summary', ['item_count' => 3, 'out_count' => 1, 'reorder_count' => 1, 'adequate_count' => 1])
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $fixtures['LOW'])->assertJsonPath('data.0.stock', 2);
        $this->getJson($report.'&stock_state=out')->assertOk()->assertJsonPath('data.0.id', $fixtures['OUT']);
        $this->getJson($report.'&stock_state=adequate')->assertOk()->assertJsonPath('data.0.id', $fixtures['ADEQUATE']);

        $moves = self::ROOT."/items/{$fixtures['LOW']}/movements";
        $extra = $this->postJson($moves, ['kind' => 'receipt', 'quantity' => 5,
            'reason' => 'Fictional special shipment', 'request_key' => (string) Str::uuid()])->assertCreated()->json('data.id');
        $reverse = $this->postJson($moves, ['kind' => 'reversal', 'reversal_of_id' => $extra,
            'reason' => 'Fictional correction note', 'request_key' => (string) Str::uuid()])->assertCreated()->json('data.id');
        $this->getJson($moves.'?q=special%20shipment&per_page=1')->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('stock', 2)->assertJsonPath('data.0.id', $extra)->assertJsonPath('data.0.reversed_by_id', $reverse);
        $this->patchJson(self::ROOT.'/categories/'.$category, ['expected_version' => 1, 'is_active' => false])->assertOk();
        $this->postJson(self::ROOT.'/items', ['code' => 'NOT-ACTIVE', 'name' => 'Fictional item', 'unit' => 'Piece', 'category_id' => $category])
            ->assertUnprocessable()->assertJsonValidationErrors('category_id');
        $this->getJson($report)->assertOk()->assertJsonPath('meta.total', 3);

        $foreign = School::query()->create(['name' => 'Fictional other audit school', 'code' => 'INV-REMOTE']);
        $this->sign($this->actor($foreign, 'category-outsider', [InventoryAccess::VIEW, InventoryAccess::MANAGE]));
        $this->getJson($report)->assertNotFound();
        $this->postJson(self::ROOT.'/items', ['code' => 'FOREIGN-CAT', 'name' => 'Fictional unauthorized item', 'unit' => 'Piece', 'category_id' => $category])
            ->assertNotFound();
        try {
            DB::transaction(fn () => StudentData::insert(InventoryAccess::ITEMS, $foreign->id,
                ['code' => 'FOREIGN-DB', 'name' => 'Fictional invalid row', 'unit' => 'Piece', 'category_id' => $category]));
            $this->fail('The composite category foreign key must reject cross-school assignment.');
        } catch (QueryException) {
            $this->assertDatabaseMissing(InventoryAccess::ITEMS, ['code' => 'FOREIGN-DB']);
        }
    }

    public function test_damage_history_retains_asset_custody_and_requires_current_authorization(): void
    {
        $this->sign($this->operator);
        $staff = StudentData::insert('staff', $this->school->id, ['name' => 'Fictional current holder', 'employee_no' => 'FIC-DMG']);
        $asset = $this->postJson(self::ROOT.'/assets', ['code' => 'TEST-DMG', 'name' => 'Fictional laptop'])->assertCreated()->json('data.id');
        $path = self::ROOT."/assets/{$asset}";
        $this->postJson($path.'/actions', ['action' => 'assign', 'reason' => 'Fictional custody handover', 'staff_id' => $staff,
            'expected_version' => 1, 'request_key' => (string) Str::uuid()])->assertCreated();
        $damage = ['action' => 'damage', 'reason' => 'Fictional observed cracked hinge', 'expected_version' => 2, 'request_key' => (string) Str::uuid()];
        $event = $this->postJson($path.'/actions', $damage)->assertCreated()->assertJsonPath('data.from_status', 'assigned')
            ->assertJsonPath('data.to_status', 'assigned')->assertJsonPath('data.from_staff_id', $staff)
            ->assertJsonPath('data.to_staff_id', $staff)->json('data.id');
        $this->postJson($path.'/actions', $damage)->assertOk()->assertJsonPath('data.id', $event);
        $this->postJson($path.'/actions', array_replace($damage, ['reason' => ' ', 'request_key' => (string) Str::uuid()]))
            ->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->getJson($path.'/history?q=cracked%20hinge')->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $event)->assertJsonPath('data.0.to_staff_name', 'Fictional current holder');
        $this->getJson(self::ROOT.'/assets?status=assigned')->assertOk()->assertJsonPath('data.0.staff_id', $staff);
        $this->assertDatabaseHas('audit_logs', ['action' => 'inventory.asset.damage', 'subject_id' => $asset]);
        $this->sign($this->actor($this->school, 'damage-viewer', [InventoryAccess::VIEW]));
        $this->postJson($path.'/actions', $damage)->assertForbidden();
        $this->getJson($path.'/history')->assertOk()->assertJsonPath('meta.total', 3);
    }

    private function actor(School $school, string $key, array $capabilities): User
    {
        $role = $school->roles()->create(['name' => $key, 'slug' => $key]);
        foreach ($capabilities as $capability) {
            $role->permissions()->attach(Permission::query()->firstOrCreate(['name' => $capability], ['label' => $capability]));
        }
        $user = $school->users()->create(['name' => 'Fictional '.$key, 'email' => $key.'@inventory.example.test',
            'password' => 'Fictional test passphrase only!', 'is_active' => true]);
        $user->roles()->attach($role);

        return $user->refresh();
    }

    private function sign(User $user): void
    {
        $this->flushSession();
        $this->withSession([Sessions::EPOCH_KEY => $user->session_epoch])->actingAs($user, 'web');
    }
}
