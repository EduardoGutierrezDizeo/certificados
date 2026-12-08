<?php

use App\Models\CertificateRequest;
use App\Models\ConsultationRequest;
use App\Models\Subject;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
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

function juridicaPayload(array $overrides = []): array
{
    return array_merge([
        'person_type' => 'juridica',
        'document_type' => 'NIT',
        'document_number' => '900.123.456-7',
        'company_name' => 'ACME S.A.S.',
        'sites' => ['comptroller_legal', 'attorney_general'],
    ], $overrides);
}

function juridicaSubject(User $lawyer, string $documentNumber = '9001234567', array $overrides = []): Subject
{
    return Subject::create(array_merge([
        'lawyer_id' => $lawyer->id,
        'document_type' => 'NIT',
        'document_number' => $documentNumber,
        'company_name' => 'ACME S.A.S.',
    ], $overrides));
}

function juridicaConsultation(User $lawyer, Subject $subject): ConsultationRequest
{
    return ConsultationRequest::create([
        'lawyer_id' => $lawyer->id,
        'subject_id' => $subject->id,
        'status' => 'success',
    ]);
}

it('creates a legal person consultation with normalized NIT and the selected sites', function (): void {
    $payloads = [];

    Redis::shouldReceive('rpush')
        ->twice()
        ->andReturnUsing(function (string $key, string $value) use (&$payloads): void {
            $payloads[] = json_decode($value, true);
        });

    $response = $this->post(route('consultation-requests.store'), juridicaPayload());

    $response->assertRedirect();
    $response->assertSessionHasNoErrors();

    $subject = Subject::firstWhere('document_number', '9001234567');

    expect($subject)->not->toBeNull()
        ->and($subject->document_type)->toBe('NIT')
        ->and($subject->full_name)->toBeNull()
        ->and($subject->company_name)->toBe('ACME S.A.S.')
        ->and($subject->issuance_date)->toBeNull();

    $consultation = ConsultationRequest::first();

    expect($consultation)->not->toBeNull();

    $sites = $consultation->certificateRequests()->pluck('site')->sort()->values()->all();

    expect($sites)->toBe(['attorney_general', 'comptroller_legal'])
        ->and($consultation->certificateRequests()->count())->toBe(2);

    expect($payloads)->toHaveCount(2);

    $comptrollerPayload = collect($payloads)->firstWhere('site', 'comptroller_legal');
    $comptrollerCertificate = $consultation->certificateRequests()->where('site', 'comptroller_legal')->first();

    expect($comptrollerPayload)->toBe([
        'certificate_request_id' => $comptrollerCertificate->id,
        'site' => 'comptroller_legal',
        'document_type' => 'NIT',
        'document_number' => '9001234567',
        'full_name' => null,
        'issuance_date' => null,
    ]);

    $attorneyPayload = collect($payloads)->firstWhere('site', 'attorney_general');

    expect(array_keys($attorneyPayload))->toBe([
        'certificate_request_id',
        'site',
        'document_type',
        'document_number',
        'full_name',
        'issuance_date',
    ])->and($attorneyPayload['document_number'])->toBe('9001234567');

    expect(collect($payloads)->pluck('site')->all())->toBe(['attorney_general', 'comptroller_legal']);
});

it('updates the company name when the legal person subject already exists', function (): void {
    $subject = juridicaSubject($this->user, '9001234567', [
        'full_name' => 'Nombre anterior',
        'company_name' => null,
    ]);

    Redis::shouldReceive('rpush')->once();

    $this->post(route('consultation-requests.store'), juridicaPayload([
        'company_name' => 'Razón Social Nueva S.A.S.',
        'sites' => ['comptroller_legal'],
    ]))->assertSessionHasNoErrors();

    $subject->refresh();

    expect($subject->company_name)->toBe('Razón Social Nueva S.A.S.')
        ->and($subject->full_name)->toBeNull()
        ->and($subject->issuance_date)->toBeNull();
});

it('rejects a NIT that is not exactly 10 digits', function (string $documentNumber): void {
    $this->post(route('consultation-requests.store'), juridicaPayload([
        'document_number' => $documentNumber,
    ]))->assertSessionHasErrors([
        'document_number' => 'El NIT debe tener 10 dígitos (9 del NIT más el dígito de verificación)',
    ]);

    expect(Subject::count())->toBe(0)
        ->and(ConsultationRequest::count())->toBe(0);
})->with([
    '9 digits' => ['900.123.45-6'],
    '11 digits' => ['900.123.456-78'],
]);

it('returns json validation errors when the form requests json', function (): void {
    $this->postJson(route('consultation-requests.store'), juridicaPayload([
        'document_number' => '900.123.456',
    ]))->assertUnprocessable()
        ->assertJsonValidationErrors([
            'document_number' => 'El NIT debe tener 10 dígitos (9 del NIT más el dígito de verificación)',
        ]);

    expect(Subject::count())->toBe(0)
        ->and(ConsultationRequest::count())->toBe(0);
});

it('rejects invalid sites for a legal person', function (string $site): void {
    $this->post(route('consultation-requests.store'), juridicaPayload([
        'sites' => [$site],
    ]))->assertSessionHasErrors([
        'sites.0' => 'El sitio seleccionado no es válido para persona jurídica.',
    ]);

    expect(Subject::count())->toBe(0);
})->with(['rnmc', 'judicial_police', 'comptroller']);

it('requires the company name for a legal person', function (): void {
    $payload = juridicaPayload();
    unset($payload['company_name']);

    $this->post(route('consultation-requests.store'), $payload)
        ->assertSessionHasErrors([
            'company_name' => 'La razón social es obligatoria para personas jurídicas.',
        ]);

    expect(Subject::count())->toBe(0);
});

it('rejects comptroller_legal for a natural person', function (): void {
    $this->post(route('consultation-requests.store'), [
        'person_type' => 'natural',
        'document_type' => 'CE',
        'document_number' => '123456789',
        'full_name' => 'Persona Natural',
        'sites' => ['comptroller_legal'],
    ])->assertSessionHasErrors([
        'sites.0' => 'El sitio seleccionado no es válido para persona natural.',
    ]);

    expect(Subject::count())->toBe(0);
});

it('forces NIT and ignores natural person fields when document_type is manipulated', function (): void {
    Redis::shouldReceive('rpush')->once();

    $this->post(route('consultation-requests.store'), juridicaPayload([
        'document_type' => 'CC',
        'document_number' => '900.123.456-7',
        'full_name' => 'Nombre que debe ignorarse',
        'issuance_date' => '2020-01-01',
        'sites' => ['comptroller_legal'],
    ]))->assertSessionHasNoErrors();

    $subject = Subject::firstWhere('document_number', '9001234567');

    expect($subject)->not->toBeNull()
        ->and($subject->document_type)->toBe('NIT')
        ->and($subject->full_name)->toBeNull()
        ->and($subject->issuance_date)->toBeNull()
        ->and($subject->company_name)->toBe('ACME S.A.S.');
});

it('keeps the natural person flow working with the four existing sites', function (): void {
    $payloads = [];

    Redis::shouldReceive('rpush')
        ->times(4)
        ->andReturnUsing(function (string $key, string $value) use (&$payloads): void {
            $payloads[] = json_decode($value, true);
        });

    $this->post(route('consultation-requests.store'), [
        'document_type' => 'CC',
        'document_number' => '1234567890',
        'full_name' => 'Juan Perez',
        'issuance_date' => '1990-01-01',
        'sites' => ['rnmc', 'comptroller', 'judicial_police', 'attorney_general'],
    ])->assertSessionHasNoErrors();

    $subject = Subject::firstWhere('document_number', '1234567890');

    expect($subject)->not->toBeNull()
        ->and($subject->document_type)->toBe('CC')
        ->and($subject->full_name)->toBe('Juan Perez')
        ->and($subject->company_name)->toBeNull();

    $consultation = ConsultationRequest::first();

    expect($consultation->certificateRequests()->count())->toBe(4);

    expect(collect($payloads)->pluck('site')->sort()->values()->all())->toBe([
        'attorney_general',
        'comptroller',
        'judicial_police',
        'rnmc',
    ]);

    $rnmcPayload = collect($payloads)->firstWhere('site', 'rnmc');

    expect($rnmcPayload)->toBe([
        'certificate_request_id' => $consultation->certificateRequests()->where('site', 'rnmc')->first()->id,
        'site' => 'rnmc',
        'document_type' => 'CC',
        'document_number' => '1234567890',
        'full_name' => 'Juan Perez',
        'issuance_date' => '01/01/1990',
    ]);
});

it('downloads an individual comptroller_legal certificate with the expected filename', function (): void {
    Storage::fake('local');
    config(['filesystems.default' => 'local']);

    $subject = juridicaSubject($this->user);
    $consultation = juridicaConsultation($this->user, $subject);

    Storage::disk('local')->put('certificates/test/comptroller_legal.pdf', 'pdf-content');

    $certificate = CertificateRequest::create([
        'consultation_request_id' => $consultation->id,
        'site' => 'comptroller_legal',
        'status' => 'success',
        'pdf_path' => 'certificates/test/comptroller_legal.pdf',
        'pdf_generated_at' => now(),
    ]);

    $response = $this->get(route('certificate-requests.download', $certificate));

    $response->assertOk()
        ->assertDownload('9001234567 - Contraloria Juridica.pdf');
});

it('downloads a zip with the comptroller_legal certificate using the expected inner filename', function (): void {
    Storage::fake('local');
    config(['filesystems.default' => 'local']);

    $subject = juridicaSubject($this->user);
    $consultation = juridicaConsultation($this->user, $subject);

    Storage::disk('local')->put('certificates/test/comptroller_legal.pdf', 'pdf-content');

    CertificateRequest::create([
        'consultation_request_id' => $consultation->id,
        'site' => 'comptroller_legal',
        'status' => 'success',
        'pdf_path' => 'certificates/test/comptroller_legal.pdf',
        'pdf_generated_at' => now(),
    ]);

    $response = $this->get(route('consultation-requests.download-zip', $consultation));

    $response->assertOk()
        ->assertDownload('ACME S.A.S. - 9001234567.zip');

    $zipPath = $response->baseResponse->getFile()->getPathname();

    $archive = new ZipArchive;
    expect($archive->open($zipPath))->toBeTrue()
        ->and($archive->numFiles)->toBe(1)
        ->and($archive->getNameIndex(0))->toBe('Contraloria Juridica.pdf')
        ->and($archive->getFromIndex(0))->toBe('pdf-content');

    $archive->close();
});

it('accepts comptroller_legal as a certificate_requests.site value', function (): void {
    $subject = juridicaSubject($this->user);
    $consultation = juridicaConsultation($this->user, $subject);

    $certificate = CertificateRequest::create([
        'consultation_request_id' => $consultation->id,
        'site' => 'comptroller_legal',
        'status' => 'pending',
    ]);

    expect($certificate->fresh()->site)->toBe('comptroller_legal');
});

it('accepts the legal person payload exactly as the form sends it without natural fields', function (): void {
    Redis::shouldReceive('rpush')->once();

    $this->post(route('consultation-requests.store'), [
        'person_type' => 'juridica',
        'document_number' => '900.123.456-7',
        'company_name' => 'ACME S.A.S.',
        'sites' => ['comptroller_legal'],
    ])->assertSessionHasNoErrors();

    $subject = Subject::firstWhere('document_number', '9001234567');

    expect($subject)->not->toBeNull()
        ->and($subject->document_type)->toBe('NIT')
        ->and($subject->full_name)->toBeNull()
        ->and($subject->issuance_date)->toBeNull();
});

it('renders the create view with both person type options and the legal comptroller site', function (): void {
    $this->get(route('consultation-requests.create'))
        ->assertOk()
        ->assertSee('Persona natural')
        ->assertSee('Persona jurídica')
        ->assertSee('name="person_type"', false)
        ->assertSee('value="comptroller_legal"', false)
        ->assertSee('Antecedentes fiscales')
        ->assertSee('10 dígitos, incluye el dígito de verificación')
        ->assertSee('900.123.456-7');
});

it('renders a legal person consultation with its company name and site label', function (): void {
    $subject = juridicaSubject($this->user);

    $consultation = juridicaConsultation($this->user, $subject);

    CertificateRequest::create([
        'consultation_request_id' => $consultation->id,
        'site' => 'comptroller_legal',
        'status' => 'pending',
    ]);

    $this->get(route('consultation-requests.show', $consultation))
        ->assertOk()
        ->assertSee('ACME S.A.S.')
        ->assertSee('comptroller_legal')
        ->assertSee('Antecedentes fiscales (persona jurídica)');
});
