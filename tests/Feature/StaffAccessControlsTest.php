<?php

namespace Tests\Feature;

use App\Filament\Resources\OrderResource;
use App\Filament\Resources\ProductResource;
use App\Filament\Widgets\StatsOverviewWidget;
use App\Http\Middleware\EnsureStaffMfa;
use App\Models\Order;
use App\Models\User;
use App\Services\StaffTotp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery\MockInterface;
use Tests\TestCase;

class StaffAccessControlsTest extends TestCase
{
    use RefreshDatabase;

    // RFC 6238 public test vector (not a real authenticator key).
    private const FIXTURE_SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    public function test_owner_and_fulfillment_get_distinct_capabilities(): void
    {
        config(['staff-auth.require_mfa' => false]);
        $this->seed();
        $order = Order::query()->firstOrFail();
        $editOrder = route('filament.admin.resources.orders.edit', ['record' => $order]);
        $staff = User::factory()->create(['role' => 'admin', 'staff_scope' => 'fulfillment']);
        $owner = User::factory()->create(['role' => 'admin']);
        $customer = User::factory()->create(['role' => 'customer']);
        $this->assertFalse($staff->canManagePayments());
        $this->assertTrue($owner->canManagePayments());
        $this->assertFalse($customer->isStaff());

        $this->actingAs($staff);
        $this->assertTrue(OrderResource::canViewAny());
        $this->assertFalse(OrderResource::canCreate());
        $this->assertFalse(ProductResource::canViewAny());
        $this->assertFalse(StatsOverviewWidget::canView());
        $this->get(route('filament.admin.resources.orders.index'))->assertOk();
        $this->get($editOrder)->assertOk()
            ->assertDontSee('Record verified payment / refund')->assertDontSee('Print Tailor Sheet');
        $this->get(route('filament.admin.resources.products.index'))->assertForbidden();
        $this->get(route('admin.orders.tailor-sheet', ['order' => 1]))->assertForbidden();

        $this->actingAs($owner);
        $this->assertTrue(ProductResource::canViewAny());
        $this->assertTrue(StatsOverviewWidget::canView());
        $this->get(route('filament.admin.resources.products.index'))->assertOk();
        $this->get($editOrder)->assertOk()
            ->assertSee('Record verified payment / refund')->assertSee('Print Tailor Sheet');

        $this->actingAs($customer)->get(route('filament.admin.pages.dashboard'))->assertForbidden();
    }

    public function test_mfa_blocks_access_until_the_code_is_verified_and_applies_to_private_files(): void
    {
        config(['staff-auth.require_mfa' => true]);
        $this->travelTo(now()->setTimestamp(1234567890));
        $owner = $this->ownerWithFactor();

        $this->actingAs($owner);
        $this->get(route('filament.admin.pages.dashboard'))->assertRedirect(route('staff.mfa.show'));
        $this->get(route('admin.orders.tailor-sheet', ['order' => 1]))->assertRedirect(route('staff.mfa.show'));
        $this->get(route('staff.mfa.show'))->assertOk()->assertSee('Authenticator code');
        $this->post(route('staff.mfa.verify'), ['code' => '012345'])->assertUnprocessable();
        $this->post(route('staff.mfa.verify'), ['code' => '005924'])
            ->assertRedirect(route('filament.admin.pages.dashboard'))
            ->assertSessionHas(EnsureStaffMfa::SESSION_KEY.'.user', $owner->id);
        $this->get(route('filament.admin.pages.dashboard'))->assertOk();
        $this->assertContains(EnsureStaffMfa::class, Livewire::getPersistentMiddleware());

        $this->travel(5)->hours();
        $this->get(route('filament.admin.pages.dashboard'))->assertRedirect(route('staff.mfa.show'));
    }

    public function test_enrollment_is_required_for_staff_and_old_markers_do_not_survive_rotation(): void
    {
        config(['staff-auth.require_mfa' => true]);
        $owner = User::factory()->create(['role' => 'admin']);
        $this->actingAs($owner)->get(route('staff.mfa.show'))
            ->assertOk()->assertSee('No authenticator is enrolled');
        $this->post(route('staff.mfa.verify'), ['code' => '005924'])->assertForbidden();

        $owner = $this->ownerWithFactor();
        $this->actingAs($owner)->withSession([EnsureStaffMfa::SESSION_KEY => [
            'user' => $owner->id, 'version' => $owner->staff_mfa_version, 'verified_until' => now()->addHour()->timestamp,
        ]]);
        $this->get(route('filament.admin.pages.dashboard'))->assertOk();
        $owner->forceFill(['staff_mfa_version' => Str::random(32)])->save();
        $this->get(route('filament.admin.pages.dashboard'))->assertRedirect(route('staff.mfa.show'));
    }

    public function test_provisioning_requires_a_matching_code_and_persists_the_secret_encrypted(): void
    {
        $this->travelTo(now()->setTimestamp(1234567890));
        $this->partialMock(StaffTotp::class, function (MockInterface $mock): void {
            $mock->shouldReceive('newSecret')->twice()->andReturn(self::FIXTURE_SECRET);
        });
        $owner = User::factory()->create(['role' => 'admin']);
        $command = ['email' => $owner->email];
        $prompt = 'This terminal is private and not recorded. Display a new authenticator key?';
        $this->artisan('kf:staff-mfa', $command)->expectsConfirmation($prompt, 'yes')
            ->expectsQuestion('Enter the current code from the new entry', '111111')->assertFailed();
        $this->assertNull($owner->fresh()->staff_mfa_version);

        $this->artisan('kf:staff-mfa', $command)->expectsConfirmation($prompt, 'yes')
            ->expectsQuestion('Enter the current code from the new entry', '005924')->assertSuccessful();
        $this->assertNotNull($owner->fresh()->staff_mfa_version);
        $this->assertSame(self::FIXTURE_SECRET, $owner->fresh()->staff_mfa_secret);
        $this->assertNotSame(self::FIXTURE_SECRET, DB::table('users')->where('id', $owner->id)->value('staff_mfa_secret'));
        $this->assertArrayNotHasKey('staff_mfa_secret', $owner->fresh()->toArray());
        $this->assertFalse(app(StaffTotp::class)->consume($owner->fresh(), '005924'), 'Enrollment code cannot also sign in');

        $this->artisan('kf:staff-mfa', $command)->assertFailed();
    }

    public function test_totp_vector_consumption_is_single_use_and_mfa_attempts_are_limited(): void
    {
        config(['staff-auth.require_mfa' => true]);
        $totp = app(StaffTotp::class);
        $this->assertSame(1, $totp->matchingStep(self::FIXTURE_SECRET, '287082', 59));
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $totp->newSecret());

        $this->travelTo(now()->setTimestamp(1234567890));
        $owner = $this->ownerWithFactor();
        $otherRequest = $owner->fresh();
        $this->assertTrue($totp->consume($owner, '005924'));
        $this->assertFalse($totp->consume($otherRequest, '005924'));

        RateLimiter::clear('staff-mfa:user:'.$owner->id);
        RateLimiter::clear('staff-mfa:connection:127.0.0.1');
        $this->actingAs($owner);
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post(route('staff.mfa.verify'), ['code' => '111111'])->assertUnprocessable();
        }
        $this->post(route('staff.mfa.verify'), ['code' => '111111'])->assertTooManyRequests();
    }

    private function ownerWithFactor(): User
    {
        $staff = User::factory()->create(['role' => 'admin']);
        $staff->forceFill(['staff_mfa_secret' => self::FIXTURE_SECRET, 'staff_mfa_version' => Str::random(32)])->save();

        return $staff;
    }
}
