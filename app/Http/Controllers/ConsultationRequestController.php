<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreConsultationRequestRequest;
use App\Models\CertificateRequest;
use App\Models\ConsultationRequest;
use App\Models\Subject;
use App\Services\CertificateJobDispatcher;
use App\Services\LawyerStorageService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

class ConsultationRequestController extends Controller
{
    public function create()
    {
        return view('consultation-requests.create');
    }

    public function store(StoreConsultationRequestRequest $request, CertificateJobDispatcher $dispatcher, LawyerStorageService $storageService)
    {
        $validated = $request->validated();

        $n = count($validated['sites']);

        $toDelete = collect();

        if (! $storageService->hasSpaceFor($request->user(), $n)) {
            if (! $request->boolean('confirm_delete_oldest')) {
                return response()->json([
                    'needs_confirmation' => true,
                    'to_delete' => $storageService->oldestCertificatesToFree($request->user(), $n)
                        ->map(fn ($cr) => $this->toDeletePayload($cr)),
                ], 409);
            }

            $toDelete = $storageService->oldestCertificatesToFree($request->user(), $n);
        }

        $isJuridica = ($validated['person_type'] ?? 'natural') === 'juridica';

        $consultationRequest = DB::transaction(function () use ($validated, $dispatcher, $storageService, $toDelete, $isJuridica) {
            if ($toDelete->isNotEmpty()) {
                $storageService->freeCertificates($toDelete);
            }

            $subject = Subject::firstOrCreate(
                [
                    'document_type' => $validated['document_type'],
                    'document_number' => $validated['document_number'],
                ],
                [
                    'full_name' => $isJuridica ? null : ($validated['full_name'] ?? null),
                    'company_name' => $validated['company_name'] ?? null,
                    'issuance_date' => $isJuridica || ! isset($validated['issuance_date'])
                        ? null
                        : Carbon::createFromFormat('Y-m-d', $validated['issuance_date']),
                ]
            );

            if ($isJuridica) {
                $subject->fill([
                    'full_name' => null,
                    'company_name' => $validated['company_name'],
                    'issuance_date' => null,
                ])->save();
            } else {
                // Los datos del formulario son la fuente de verdad: si el abogado
                // corrige la fecha de expedición (o el nombre) al generar una nueva
                // consulta para el mismo documento, el Subject debe actualizarse.
                // Antes se conservaba el valor viejo por el `??`, así que el worker
                // seguía consultando el RNMC con la fecha de la consulta anterior.
                $subject->fill([
                    'full_name' => $validated['full_name'] ?? $subject->full_name,
                    'issuance_date' => isset($validated['issuance_date'])
                        ? Carbon::createFromFormat('Y-m-d', $validated['issuance_date'])
                        : $subject->issuance_date,
                ])->save();
            }

            $consultationRequest = ConsultationRequest::create([
                'subject_id' => $subject->id,
                'status' => 'pending',
            ]);

            $certificateRequests = collect();

            foreach ($validated['sites'] as $site) {
                $certificateRequests->push(
                    $consultationRequest->certificateRequests()->create([
                        'site' => $site,
                        'status' => 'pending',
                    ])
                );
            }

            $dispatcher->dispatchMultiple($certificateRequests);

            return $consultationRequest;
        });

        return redirect()->route('consultation-requests.show', $consultationRequest);
    }

    public function show(ConsultationRequest $consultationRequest)
    {
        $consultationRequest->load('certificateRequests', 'subject');

        $consultationRequest->certificateRequests->transform(function (CertificateRequest $cr) {
            $hasPdf = $cr->pdf_path !== null;

            return $cr
                ->setAttribute('download_url', $cr->status === 'success' && $hasPdf
                    ? route('certificate-requests.download', $cr)
                    : null)
                ->setAttribute('has_pdf', $hasPdf);
        });

        return view('consultation-requests.show', compact('consultationRequest'));
    }

    public function status(ConsultationRequest $consultationRequest)
    {
        $consultationRequest->load('certificateRequests');

        return response()->json([
            'status' => $consultationRequest->status,
            'certificates' => $consultationRequest->certificateRequests->map(fn ($cr) => [
                'id' => $cr->id,
                'site' => $cr->site,
                'status' => $cr->status,
                'error_message' => $cr->error_message,
                'has_pdf' => $cr->pdf_path !== null,
                'download_url' => $cr->status === 'success' && $cr->pdf_path !== null
                    ? route('certificate-requests.download', $cr)
                    : null,
            ]),
        ]);
    }

    public function download(CertificateRequest $certificateRequest)
    {
        abort_unless($certificateRequest->status === 'success' && $certificateRequest->pdf_path, 404);

        $perteneceAlAbogado = $certificateRequest->consultationRequest->lawyer_id === auth()->id();
        $esAdmin = auth()->user()->hasRole('admin');
        abort_unless($perteneceAlAbogado || $esAdmin, 403);

        $etiquetasSitio = [
            'rnmc' => 'RNMC',
            'judicial_police' => 'Antecedentes Judiciales',
            'comptroller' => 'Contraloria',
            'comptroller_legal' => 'Contraloria Juridica',
            'attorney_general' => 'Procuraduria',
        ];

        $numeroDocumento = $certificateRequest->consultationRequest->subject->document_number;
        $etiqueta = $etiquetasSitio[$certificateRequest->site] ?? $certificateRequest->site;
        $nombreDescarga = "{$numeroDocumento} - {$etiqueta}.pdf";

        return Storage::download($certificateRequest->pdf_path, $nombreDescarga);
    }

    public function index(Request $request)
    {
        $consultationRequests = ConsultationRequest::query()
            ->with('subject')
            ->whereHas('subject', function ($query) use ($request) {
                if ($request->filled('document_number')) {
                    $query->where('document_number', 'like', '%'.$request->string('document_number').'%');
                }
            })
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')))
            ->latest()
            ->paginate(10)
            ->withQueryString();

        return view('consultation-requests.index', compact('consultationRequests'));
    }

    public function indexStatus(Request $request)
    {
        $ids = $request->input('ids', []);

        if (empty($ids)) {
            return response()->json([]);
        }

        $statuses = ConsultationRequest::query()
            ->whereIn('id', $ids)
            ->pluck('status', 'id')
            ->all();

        return response()->json($statuses);
    }

    public function cancel(ConsultationRequest $consultationRequest)
    {
        $perteneceAlAbogado = $consultationRequest->lawyer_id === auth()->id();
        abort_unless($perteneceAlAbogado, 403);

        abort_unless(
            in_array($consultationRequest->status, ['pending', 'processing']),
            422,
            'Solo se pueden cancelar consultas en proceso.'
        );

        $consultationRequest->certificateRequests()
            ->whereIn('status', ['pending', 'processing'])
            ->update(['status' => 'cancelled']);

        $consultationRequest->update(['status' => 'cancelled']);

        return response()->json(['ok' => true]);
    }

    public function destroy(ConsultationRequest $consultationRequest)
    {
        $perteneceAlAbogado = $consultationRequest->lawyer_id === auth()->id();
        $esAdmin = auth()->user()->hasRole('admin');
        abort_unless($perteneceAlAbogado || $esAdmin, 403);

        $pdfDir = "certificates/{$consultationRequest->id}";
        if (Storage::exists($pdfDir)) {
            Storage::deleteDirectory($pdfDir);
        }

        $consultationRequest->delete();

        return redirect()->route('consultation-requests.index')
            ->with('status', 'Consulta eliminada correctamente.');
    }

    public function regenerate(ConsultationRequest $consultationRequest, CertificateJobDispatcher $dispatcher)
    {
        $perteneceAlAbogado = $consultationRequest->lawyer_id === auth()->id();
        $esAdmin = auth()->user()->hasRole('admin');
        abort_unless($perteneceAlAbogado || $esAdmin, 403);

        $sites = $consultationRequest->certificateRequests->pluck('site')->values()->all();

        $newConsultation = DB::transaction(function () use ($consultationRequest, $sites, $dispatcher) {
            $consultationRequest = ConsultationRequest::create([
                'subject_id' => $consultationRequest->subject_id,
                'status' => 'pending',
            ]);

            $certificateRequests = collect();

            foreach ($sites as $site) {
                $certificateRequests->push(
                    $consultationRequest->certificateRequests()->create([
                        'site' => $site,
                        'status' => 'pending',
                    ])
                );
            }

            $dispatcher->dispatchMultiple($certificateRequests);

            return $consultationRequest;
        });

        return redirect()->route('consultation-requests.show', $newConsultation)
            ->with('status', 'Consulta regenerada correctamente.');
    }

    public function regenerateCertificate(
        ConsultationRequest $consultationRequest,
        CertificateRequest $certificateRequest,
        CertificateJobDispatcher $dispatcher,
        LawyerStorageService $storageService,
        Request $request,
    ) {
        $perteneceAlAbogado = $consultationRequest->lawyer_id === auth()->id();
        $esAdmin = auth()->user()->hasRole('admin');
        abort_unless($perteneceAlAbogado || $esAdmin, 403);

        abort_unless($certificateRequest->consultation_request_id === $consultationRequest->id, 404);

        abort_if($certificateRequest->pdf_path, 422, 'Este certificado ya tiene un PDF generado. Para volver a generarlo, primero debes liberar espacio.');

        $n = 1;

        $toDelete = collect();

        if (! $storageService->hasSpaceFor(auth()->user(), $n)) {
            if (! $request->boolean('confirm_delete_oldest')) {
                return response()->json([
                    'needs_confirmation' => true,
                    'to_delete' => $storageService->oldestCertificatesToFree(
                        auth()->user(),
                        $n,
                        $consultationRequest->id,
                    )->map(fn ($cr) => $this->toDeletePayload($cr)),
                ], 409);
            }

            $toDelete = $storageService->oldestCertificatesToFree(
                auth()->user(),
                $n,
                $consultationRequest->id,
            );
        }

        DB::transaction(function () use ($storageService, $toDelete, $certificateRequest, $dispatcher) {
            if ($toDelete->isNotEmpty()) {
                $storageService->freeCertificates($toDelete);
            }

            $certificateRequest->update([
                'status' => 'pending',
                'error_message' => null,
            ]);

            $dispatcher->dispatch($certificateRequest);
        });

        return response()->json(['ok' => true]);
    }

    /**
     * Arma el payload de un certificado candidato a borrar para el frontend.
     */
    private function toDeletePayload(CertificateRequest $certificateRequest): array
    {
        return [
            'site' => $certificateRequest->site,
            'subject_name' => $certificateRequest->consultationRequest->subject->full_name,
            'document_number' => $certificateRequest->consultationRequest->subject->document_number,
            'pdf_generated_at' => $certificateRequest->pdf_generated_at,
        ];
    }

    private function buildZipFileName(Subject $subject): string
    {
        $companyName = trim((string) $subject->company_name);

        $baseName = $companyName !== ''
            ? "{$companyName} - {$subject->document_number}"
            : $subject->document_number;

        // Caracteres no válidos en nombres de archivo (Windows y la mayoría de sistemas).
        $baseName = preg_replace('/[<>:"\/\\\\|?*\x00-\x1F]/u', '', $baseName) ?? $baseName;
        $baseName = trim(preg_replace('/\s+/u', ' ', $baseName) ?? $baseName);

        return "{$baseName}.zip";
    }

    public function downloadZip(ConsultationRequest $consultationRequest)
    {
        $perteneceAlAbogado = $consultationRequest->lawyer_id === auth()->id();
        $esAdmin = auth()->user()->hasRole('admin');
        abort_unless($perteneceAlAbogado || $esAdmin, 403);

        $successfulCerts = $consultationRequest->certificateRequests()
            ->where('status', 'success')
            ->whereNotNull('pdf_path')
            ->get();

        abort_if($successfulCerts->isEmpty(), 404);

        $etiquetasSitio = [
            'rnmc' => 'RNMC',
            'judicial_police' => 'Antecedentes Judiciales',
            'comptroller' => 'Contraloria',
            'comptroller_legal' => 'Contraloria Juridica',
            'attorney_general' => 'Procuraduria',
        ];

        $zipFileName = $this->buildZipFileName($consultationRequest->subject);

        $tmpPath = tempnam(sys_get_temp_dir(), 'certicomp');

        if ($tmpPath === false) {
            abort(500, 'No se pudo crear el archivo comprimido');
        }

        $handedOff = false;

        try {
            $zip = new ZipArchive;

            if ($zip->open($tmpPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                abort(500, 'No se pudo crear el archivo comprimido');
            }

            $disk = Storage::disk(config('filesystems.default'));

            foreach ($successfulCerts as $cert) {
                if (! $disk->exists($cert->pdf_path)) {
                    continue;
                }

                $etiqueta = $etiquetasSitio[$cert->site] ?? $cert->site;
                $zip->addFromString("{$etiqueta}.pdf", $disk->get($cert->pdf_path));
            }

            $zip->close();

            $handedOff = true;

            return response()->download($tmpPath, $zipFileName)->deleteFileAfterSend(true);
        } finally {
            if (! $handedOff) {
                @unlink($tmpPath);
            }
        }
    }
}
