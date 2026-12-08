<?php

use App\Models\Subject;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Support\Facades\Redis;
use Tests\Concerns\RefreshDatabaseWithRoles;

uses(RefreshDatabaseWithRoles::class);

beforeEach(function (): void {
    $this->user = User::factory()->create([
        'email_verified_at' => now(),
        'current_session_id' => null,
        'must_change_password' => false,
        'terms_version_accepted' => config('legal.terms_version'),
    ]);
    $this->user->assignRole('abogado');

    $plan = SubscriptionPlan::factory()->create();
    Subscription::factory()->create([
        'user_id' => $this->user->id,
        'subscription_plan_id' => $plan->id,
        'status' => 'active',
        'starts_at' => now(),
        'ends_at' => now()->addMonth(),
    ]);

    $this->actingAs($this->user);
});

it('updates the issuance date and name when re-querying an existing subject', function (): void {
    $subject = Subject::create([
        'lawyer_id' => $this->user->id,
        'document_type' => 'CC',
        'document_number' => '101543735',
        'full_name' => 'Nombre anterior',
        'issuance_date' => '1992-06-16',
    ]);

    $payloads = [];

    Redis::shouldReceive('rpush')
        ->once()
        ->andReturnUsing(function (string $key, string $value) use (&$payloads): void {
            $payloads[] = json_decode($value, true);
        });

    $this->post(route('consultation-requests.store'), [
        'person_type' => 'natural',
        'document_type' => 'CC',
        'document_number' => '101543735',
        'full_name' => 'Nombre actualizado',
        'issuance_date' => '2010-06-16',
        'sites' => ['rnmc'],
    ])->assertSessionHasNoErrors();

    $subject->refresh();

    expect($subject->issuance_date->format('Y-m-d'))->toBe('2010-06-16')
        ->and($subject->full_name)->toBe('Nombre actualizado');

    expect($payloads)->toHaveCount(1)
        ->and($payloads[0]['document_number'])->toBe('101543735')
        ->and($payloads[0]['issuance_date'])->toBe('16/06/2010')
        ->and($payloads[0]['full_name'])->toBe('Nombre actualizado');
});
