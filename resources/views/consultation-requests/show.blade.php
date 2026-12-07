<x-app-layout>
    <x-slot name="header">
        <h2 class="font-serif text-2xl text-ink-700">
            {{ $consultationRequest->subject->full_name ?: ($consultationRequest->subject->company_name ?: 'Consulta #' . $consultationRequest->id) }}
        </h2>
        <p class="text-sm text-carbon/60 mt-1 font-mono">
            {{ $consultationRequest->subject->document_type }} {{ $consultationRequest->subject->document_number }}
        </p>
    </x-slot>

    <div x-data="consultationProgress({{ $consultationRequest->id }}, {{ $consultationRequest->certificateRequests->toJson() }})"
        x-init="init()" class="max-w-3xl space-y-4">
        <template x-if="!allDone">
            <div class="flex items-center gap-2 text-sm text-carbon/60">
                <svg class="animate-spin h-4 w-4 text-brass-500" fill="none" viewBox="0 0 24 24">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
                </svg>
                Procesando, puedes esperar aquí o volver más tarde — tu progreso se guarda.
            </div>
        </template>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <template x-for="cert in certificates" :key="cert.id">
                <div class="bg-white border border-ink-100 rounded-lg p-5 flex items-start gap-4">

                    <div class="shrink-0 h-12 w-12 rounded-full border-2 flex items-center justify-center" :class="{
                            'border-ink-100 text-ink-100': cert.status === 'pending',
                            'border-brass-400 text-brass-500': cert.status === 'processing',
                            'border-green-600 bg-green-50 text-green-600': cert.status === 'success',
                            'border-rust bg-rust/5 text-rust': cert.status === 'failed',
                            'border-carbon/20 text-carbon/30': cert.status === 'cancelled',
                         }">
                        <svg x-show="cert.status === 'pending'" class="h-5 w-5" fill="none" stroke="currentColor"
                            viewBox="0 0 24 24">
                            <circle cx="12" cy="12" r="9" stroke-width="1.5" />
                        </svg>
                        <svg x-show="cert.status === 'processing'" class="h-5 w-5 animate-spin" fill="none"
                            viewBox="0 0 24 24">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3">
                            </circle>
                            <path class="opacity-75" fill="currentColor"
                                d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
                        </svg>
                        <svg x-show="cert.status === 'success'" class="h-6 w-6" fill="none" stroke="currentColor"
                            viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5"
                                d="M5 13l4 4L19 7" />
                        </svg>
                        <svg x-show="cert.status === 'failed'" class="h-6 w-6" fill="none" stroke="currentColor"
                            viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5"
                                d="M6 18L18 6M6 6l12 12" />
                        </svg>
                        <svg x-show="cert.status === 'cancelled'" class="h-5 w-5" fill="none" stroke="currentColor"
                            viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5"
                                d="M18.364 18.364A9 9 0 005.636 5.636m12.728 12.728A9 9 0 015.636 5.636m12.728 12.728L5.636 5.636" />
                        </svg>
                    </div>

                    <div class="min-w-0 flex-1">
                        <p class="text-sm font-medium text-carbon" x-text="siteLabel(cert.site)"></p>

                        <p x-show="cert.status === 'pending'" class="text-xs text-carbon/50 mt-0.5">En cola...</p>
                        <p x-show="cert.status === 'processing'" class="text-xs text-brass-600 mt-0.5">Procesando...</p>
                        <p x-show="cert.status === 'cancelled'" class="text-xs text-carbon/40 mt-0.5">Cancelado</p>
                        <p x-show="cert.status === 'failed'" class="text-xs text-rust mt-0.5"
                            x-text="cert.error_message"></p>
                        <button x-show="cert.status === 'failed'" @click="regenerarCertificado(cert)"
                            class="inline-flex items-center gap-1 text-xs font-medium text-ink-700 hover:text-brass-600 mt-1">
                            Reintentar
                            <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" />
                            </svg>
                        </button>

                        <template x-if="cert.status === 'success' && cert.has_pdf">
                            <a :href="cert.download_url"
                                class="inline-flex items-center gap-1 text-xs font-medium text-ink-700 hover:text-brass-600 mt-1">
                                Descargar PDF
                                <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                        d="M12 4v12m0 0l-4-4m4 4l4-4M4 20h16" />
                                </svg>
                            </a>
                        </template>

                        <template x-if="cert.status === 'success' && !cert.has_pdf">
                            <div class="mt-1">
                                <p class="text-xs text-rust">
                                    Este certificado se generó antes pero el archivo ya no está disponible — vuelve a generarlo.
                                </p>
                                <button @click="regenerarCertificado(cert)"
                                    class="inline-flex items-center gap-1 text-xs font-medium text-ink-700 hover:text-brass-600 mt-1">
                                    Regenerar certificado
                                    <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                            d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" />
                                    </svg>
                                </button>
                            </div>
                        </template>
                    </div>
                </div>
            </template>
        </div>

        <div class="pt-2 flex items-center gap-4">
            <a href="{{ route('dashboard') }}" class="text-sm text-ink-700 hover:text-brass-600 font-medium">
                ← Generar otra consulta
            </a>

            <template x-if="!allDone">
                <button @click="cancelarGeneracion()"
                        class="inline-flex items-center gap-1.5 text-sm font-medium text-rust/70 hover:text-rust transition">
                    <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M6 18L18 6M6 6l12 12" />
                    </svg>
                    Cancelar generación
                </button>
            </template>

            <template x-if="allDone">
                <button @click="regenerarConsulta()"
                        class="inline-flex items-center gap-1.5 text-sm font-medium text-ink-700 hover:text-brass-600">
                    <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" />
                    </svg>
                    Regenerar esta consulta
                </button>
            </template>

            <template x-if="allDone && hasSuccess">
                <a href="{{ route('consultation-requests.download-zip', $consultationRequest) }}"
                   class="inline-flex items-center gap-1.5 text-sm font-medium text-white bg-ink-700 hover:bg-ink-800 px-4 py-2 rounded-md transition">
                    <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M12 4v12m0 0l-4-4m4 4l4-4M4 20h16" />
                    </svg>
                    Descargar comprimido
                </a>
            </template>
        </div>
    </div>

    @include('storage.partials.manage-modal')

    <script>
        function consultationProgress(id, initialCertificates) {
            return {
                certificates: initialCertificates,
                pollTimer: null,
                cancelUrl: '{{ route("consultation-requests.cancel", $consultationRequest) }}',
                regenerateUrl: '{{ route("consultation-requests.regenerate", $consultationRequest) }}',
                csrfToken: document.querySelector('meta[name="csrf-token"]').content,

                get allDone() {
                    return this.certificates.every(c => c.status === 'success' || c.status === 'failed');
                },

                get hasSuccess() {
                    return this.certificates.some(c => c.status === 'success');
                },

                siteLabel(site) {
                    const labels = {
                        rnmc: 'Medidas Correctivas (RNMC)',
                        judicial_police: 'Antecedentes Judiciales',
                        comptroller: 'Antecedentes Fiscales',
                        comptroller_legal: 'Antecedentes fiscales (persona jurídica)',
                        attorney_general: 'Antecedentes Disciplinarios',
                    };
                    return labels[site] ?? site;
                },

                init() {
                    if (this.pollTimer) return;
                    if (this.allDone) return;

                    this.pollTimer = setInterval(async () => {
                        try {
                            const res = await fetch(`/consultation-requests/${id}/status`);
                            const data = await res.json();
                            this.certificates = data.certificates;

                            if (this.allDone) {
                                clearInterval(this.pollTimer);
                                this.pollTimer = null;
                            }
                        } catch (e) {
                            console.error('Error consultando estado:', e);
                        }
                    }, 3000);
                },

                async cancelarGeneracion() {
                    const result = await swalConfirm({
                        title: 'Cancelar generación',
                        text: 'Se detendrá el procesamiento de todos los certificados pendientes.',
                        icon: 'warning',
                        confirmButtonText: 'Sí, cancelar',
                        cancelButtonText: 'Volver',
                        confirmButtonColor: '#B54B3F',
                    });
                    if (!result.isConfirmed) return;

                    try {
                        const res = await fetch(this.cancelUrl, {
                            method: 'POST',
                            headers: { 'X-CSRF-TOKEN': this.csrfToken },
                        });
                        if (res.ok) {
                            this.certificates = this.certificates.map(c =>
                                (c.status === 'pending' || c.status === 'processing')
                                    ? { ...c, status: 'cancelled' }
                                    : c
                            );
                            clearInterval(this.pollTimer);
                            this.pollTimer = null;
                        }
                    } catch (e) {
                        console.error('Error cancelando:', e);
                    }
                },

                async regenerarCertificado(cert) {
                    const url = `/consultation-requests/${id}/certificates/${cert.id}/regenerate`;

                    const send = (body) => fetch(url, {
                        method: 'POST',
                        headers: { 'X-CSRF-TOKEN': this.csrfToken },
                        body,
                    });

                    try {
                        let res = await send(null);

                        if (res.status === 409) {
                            const result = await certicheckStorageConflict(res);

                            if (!result.isConfirmed) {
                                window.dispatchEvent(new CustomEvent('open-manage-modal', {
                                    detail: { needed: 1 },
                                }));
                                return;
                            }

                            const withConfirmation = new FormData();
                            withConfirmation.append('confirm_delete_oldest', '1');

                            res = await send(withConfirmation);

                            if (res.status === 409) {
                                await certicheckStorageConflict(res);
                                return;
                            }
                        }

                        if (!res.ok) {
                            console.error('Error regenerando certificado:', res.status);
                            return;
                        }

                        cert.status = 'processing';
                        this.init();
                    } catch (e) {
                        console.error('Error regenerando certificado:', e);
                    }
                },

                async regenerarConsulta() {
                    const result = await swalConfirm({
                        title: 'Regenerar consulta',
                        text: 'Se creará una nueva consulta con los mismos datos y sitios.',
                        icon: 'question',
                        confirmButtonText: 'Sí, regenerar',
                        cancelButtonText: 'Cancelar',
                    });
                    if (!result.isConfirmed) return;

                    const form = document.createElement('form');
                    form.method = 'POST';
                    form.action = this.regenerateUrl;
                    form.innerHTML = `
                        <input type="hidden" name="_token" value="${this.csrfToken}">
                        <input type="hidden" name="_method" value="POST">
                    `;
                    document.body.appendChild(form);
                    form.submit();
                },
            };
        }
    </script>
</x-app-layout>