<x-app-layout>
    <x-slot name="header">
        <h2 class="font-serif text-2xl text-ink-700">Nueva consulta</h2>
        <p class="text-sm text-carbon/60 mt-1">Selecciona los certificados que necesitas generar.</p>
    </x-slot>

    <div class="max-w-3xl">
        <form method="POST" action="{{ route('consultation-requests.store') }}"
              x-data="consultationForm()" @submit.prevent="submitForm($event)" @input="errors = {}">
            @csrf

            <div class="bg-white border border-ink-100 rounded-lg p-6 space-y-6">
                <div>
                    <h3 class="font-serif text-lg text-ink-700 mb-4">Tipo de persona</h3>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <label @click.prevent="setPersonType('natural')" class="flex items-start gap-3 border border-ink-100 rounded-md p-4 cursor-pointer has-[:checked]:border-brass-500 has-[:checked]:bg-brass-50 transition">
                            <input type="checkbox"
                                   value="natural"
                                   data-person-type-option
                                   :checked="personType === 'natural'"
                                   @keydown.space.prevent="setPersonType('natural')"
                                   class="mt-0.5 rounded border-ink-100 text-brass-500 focus:ring-brass-500">
                            <span>
                                <span class="block text-sm font-medium text-carbon">Persona natural</span>
                                <span class="block text-xs text-carbon/50">Cédula, cédula de extranjería o pasaporte</span>
                            </span>
                        </label>

                        <label @click.prevent="setPersonType('juridica')" class="flex items-start gap-3 border border-ink-100 rounded-md p-4 cursor-pointer has-[:checked]:border-brass-500 has-[:checked]:bg-brass-50 transition">
                            <input type="checkbox"
                                   value="juridica"
                                   data-person-type-option
                                   :checked="personType === 'juridica'"
                                   @keydown.space.prevent="setPersonType('juridica')"
                                   class="mt-0.5 rounded border-ink-100 text-brass-500 focus:ring-brass-500">
                            <span>
                                <span class="block text-sm font-medium text-carbon">Persona jurídica</span>
                                <span class="block text-xs text-carbon/50">NIT y razón social</span>
                            </span>
                        </label>
                    </div>

                    <input type="hidden" name="person_type" :value="personType">

                    @error('person_type')
                        <p class="mt-2 text-xs text-rust">{{ $message }}</p>
                    @enderror
                    <p x-show="errorFor('person_type')" x-text="errorFor('person_type')" x-cloak class="mt-2 text-xs text-rust"></p>
                </div>

                <div class="border-t border-ink-100 pt-6">
                    <h3 class="font-serif text-lg text-ink-700 mb-4">Datos del consultado</h3>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div x-show="personType === 'natural'" x-cloak>
                            <label for="document_type" class="block text-sm font-medium text-carbon mb-1">Tipo de documento</label>
                            <select id="document_type" name="document_type" x-model="documentType"
                                    :disabled="personType === 'juridica'"
                                    class="w-full rounded-md border-ink-100 text-sm focus:border-ink-600 focus:ring-ink-600">
                                <option value="">Seleccione...</option>
                                <option value="CC">Cédula de Ciudadanía</option>
                                <option value="CE">Cédula de Extranjería</option>
                                <option value="PA">Pasaporte</option>
                                <option value="NIT">NIT</option>
                            </select>
                            @error('document_type')
                                <p class="mt-1 text-xs text-rust">{{ $message }}</p>
                            @enderror
                            <p x-show="errorFor('document_type')" x-text="errorFor('document_type')" x-cloak class="mt-1 text-xs text-rust"></p>
                        </div>

                        <div>
                            <label for="document_number" class="block text-sm font-medium text-carbon mb-1">
                                <span x-show="personType === 'natural'">Número de documento</span>
                                <span x-show="personType === 'juridica'" x-cloak>NIT</span>
                            </label>
                            <input type="text" id="document_number" name="document_number"
                                   value="{{ old('document_number') }}" x-model="documentNumber"
                                   :placeholder="personType === 'juridica' ? '900.123.456-7' : ''"
                                   class="w-full rounded-md border-ink-100 text-sm font-mono focus:border-ink-600 focus:ring-ink-600">
                            <p class="mt-1 text-xs text-carbon/50" x-show="personType === 'juridica'" x-cloak>
                                10 dígitos, incluye el dígito de verificación; puedes escribirlo con puntos o guiones.
                            </p>
                            <p class="mt-1 text-xs text-carbon/50" x-show="personType === 'juridica'" x-cloak>
                                <span class="font-mono" x-text="nitDigits"></span>/10 dígitos
                            </p>
                            @error('document_number')
                                <p class="mt-1 text-xs text-rust">{{ $message }}</p>
                            @enderror
                            <p x-show="errorFor('document_number')" x-text="errorFor('document_number')" x-cloak class="mt-1 text-xs text-rust"></p>
                        </div>

                        <div x-show="personType === 'natural' && documentType === 'CC'" x-cloak>
                            <label for="issuance_date" class="block text-sm font-medium text-carbon mb-1">
                                Fecha de expedición
                            </label>
                            <input type="date" id="issuance_date" name="issuance_date"
                                   value="{{ old('issuance_date') }}" x-model="issuanceDate"
                                   :disabled="personType === 'juridica'"
                                   class="w-full rounded-md border-ink-100 text-sm focus:border-ink-600 focus:ring-ink-600">
                            <p class="mt-1 text-xs text-carbon/50">Requerida para RNMC y Procuraduría.</p>
                            @error('issuance_date')
                                <p class="mt-1 text-xs text-rust">{{ $message }}</p>
                            @enderror
                            <p x-show="errorFor('issuance_date')" x-text="errorFor('issuance_date')" x-cloak class="mt-1 text-xs text-rust"></p>
                        </div>

                        <div x-show="personType === 'natural'" x-cloak>
                            <label for="full_name" class="block text-sm font-medium text-carbon mb-1">
                                Nombre completo <span class="text-carbon/40 font-normal">(opcional)</span>
                            </label>
                            <input type="text" id="full_name" name="full_name"
                                   value="{{ old('full_name') }}" x-model="fullName"
                                   :disabled="personType === 'juridica'"
                                   class="w-full rounded-md border-ink-100 text-sm focus:border-ink-600 focus:ring-ink-600">
                            <p class="mt-1 text-xs text-carbon/50">Ayuda a resolver preguntas de verificación de Procuraduría.</p>
                            <p x-show="errorFor('full_name')" x-text="errorFor('full_name')" x-cloak class="mt-1 text-xs text-rust"></p>
                        </div>

                        <div>
                            <label for="company_name" class="block text-sm font-medium text-carbon mb-1">
                                Razón social
                                <span class="text-carbon/40 font-normal" x-show="personType === 'natural'">(opcional)</span>
                                <span class="text-carbon/40 font-normal" x-show="personType === 'juridica'" x-cloak>(obligatoria)</span>
                            </label>
                            <input type="text" id="company_name" name="company_name"
                                   value="{{ old('company_name') }}" x-model="companyName"
                                   class="w-full rounded-md border-ink-100 text-sm focus:border-ink-600 focus:ring-ink-600">
                            @error('company_name')
                                <p class="mt-1 text-xs text-rust">{{ $message }}</p>
                            @enderror
                            <p x-show="errorFor('company_name')" x-text="errorFor('company_name')" x-cloak class="mt-1 text-xs text-rust"></p>
                        </div>
                    </div>
                </div>

                <div class="border-t border-ink-100 pt-6">
                    <h3 class="font-serif text-lg text-ink-700 mb-1">Certificados a generar</h3>
                    <p class="text-sm text-carbon/60 mb-4">Elige uno o varios.</p>

                    <div class="mb-3">
                        <button type="button" id="select_all_sites"
                                x-on:click="toggleAllSites()"
                                class="inline-flex items-center gap-2 text-sm font-medium px-4 py-2 rounded-md border transition"
                                :class="allChecked ? 'bg-ink-700 text-white border-ink-700 hover:bg-ink-800' : 'bg-white text-ink-700 border-ink-200 hover:bg-ink-50'">
                            <svg x-show="!allChecked" class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                            </svg>
                            <svg x-show="allChecked" class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z" />
                            </svg>
                            Seleccionar todos
                        </button>
                    </div>

                    <div x-show="personType === 'natural'" x-cloak class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        @foreach ([
                            'rnmc' => ['Medidas Correctivas', 'RNMC — Policía Nacional'],
                            'judicial_police' => ['Antecedentes Judiciales', 'Policía Nacional'],
                            'comptroller' => ['Antecedentes Fiscales', 'Contraloría General'],
                            'attorney_general' => ['Antecedentes Disciplinarios', 'Procuraduría General'],
                        ] as $value => [$title, $subtitle])
                            <label class="flex items-start gap-3 border border-ink-100 rounded-md p-4 cursor-pointer has-[:checked]:border-brass-500 has-[:checked]:bg-brass-50 transition">
                                <input type="checkbox" name="sites[]" value="{{ $value }}"
                                       x-model="selectedSites"
                                       :disabled="personType === 'juridica'"
                                       class="site-checkbox mt-0.5 rounded border-ink-100 text-brass-500 focus:ring-brass-500">
                                <span>
                                    <span class="block text-sm font-medium text-carbon">{{ $title }}</span>
                                    <span class="block text-xs text-carbon/50">{{ $subtitle }}</span>
                                </span>
                            </label>
                        @endforeach
                    </div>

                    <div x-show="personType === 'juridica'" x-cloak class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        @foreach ([
                            'comptroller_legal' => ['Antecedentes fiscales', 'Contraloría General — persona jurídica'],
                            'attorney_general' => ['Antecedentes disciplinarios', 'Procuraduría General'],
                        ] as $value => [$title, $subtitle])
                            <label class="flex items-start gap-3 border border-ink-100 rounded-md p-4 cursor-pointer has-[:checked]:border-brass-500 has-[:checked]:bg-brass-50 transition">
                                <input type="checkbox" name="sites[]" value="{{ $value }}"
                                       x-model="selectedSites"
                                       :disabled="personType === 'natural'"
                                       class="site-checkbox mt-0.5 rounded border-ink-100 text-brass-500 focus:ring-brass-500">
                                <span>
                                    <span class="block text-sm font-medium text-carbon">{{ $title }}</span>
                                    <span class="block text-xs text-carbon/50">{{ $subtitle }}</span>
                                </span>
                            </label>
                        @endforeach
                    </div>

                    @error('sites')
                        <p class="mt-2 text-xs text-rust">{{ $message }}</p>
                    @enderror
                    @error('sites.*')
                        <p class="mt-2 text-xs text-rust">{{ $message }}</p>
                    @enderror
                    <p x-show="errorFor('sites')" x-text="errorFor('sites')" x-cloak class="mt-2 text-xs text-rust"></p>
                </div>
            </div>

            <div class="mt-6 flex justify-end">
                <button type="submit"
                        class="inline-flex items-center gap-2 bg-ink-700 hover:bg-ink-800 text-white text-sm font-medium px-6 py-3 rounded-md transition">
                    Generar certificados
                </button>
            </div>
        </form>
    </div>

    @include('storage.partials.manage-modal')

    <script>
        function consultationForm() {
            return {
                personType: @js(old('person_type') === 'juridica' ? 'juridica' : 'natural'),
                documentType: '',
                documentNumber: @js(old('document_number', '')),
                issuanceDate: @js(old('issuance_date', '')),
                fullName: @js(old('full_name', '')),
                companyName: @js(old('company_name', '')),
                selectedSites: @js((array) old('sites', [])),
                allChecked: false,
                errors: {},

                init() {
                    if (this.personType === 'juridica') {
                        this.documentType = 'NIT';
                    }

                    this.syncPersonTypeOptions();
                },

                get nitDigits() {
                    return (this.documentNumber || '').replace(/\D/g, '').length;
                },

                syncPersonTypeOptions() {
                    this.$nextTick(() => {
                        this.$root.querySelectorAll('[data-person-type-option]').forEach((input) => {
                            input.checked = input.value === this.personType;
                        });
                    });
                },

                errorFor(field) {
                    if (this.errors[field]) {
                        return this.errors[field];
                    }

                    const nested = Object.keys(this.errors).find((key) => key.startsWith(`${field}.`));

                    return nested ? this.errors[nested] : '';
                },

                setPersonType(type) {
                    if (this.personType === type) {
                        this.syncPersonTypeOptions();

                        return;
                    }

                    const digits = (this.documentNumber || '').replace(/\D/g, '');
                    const shouldKeepNumber = type === 'juridica'
                        ? digits.length === 10
                        : digits.length > 0;

                    this.personType = type;
                    this.documentNumber = shouldKeepNumber ? this.documentNumber : '';
                    this.documentType = type === 'juridica' ? 'NIT' : '';
                    this.issuanceDate = '';
                    this.fullName = '';
                    this.selectedSites = [];
                    this.allChecked = false;
                    this.errors = {};
                    this.syncPersonTypeOptions();
                },

                toggleAllSites() {
                    this.allChecked = !this.allChecked;

                    this.selectedSites = this.allChecked
                        ? (this.personType === 'juridica'
                            ? ['comptroller_legal', 'attorney_general']
                            : ['rnmc', 'judicial_police', 'comptroller', 'attorney_general'])
                        : [];
                },

                postForm(form, formData = null) {
                    return fetch(form.action, {
                        method: 'POST',
                        body: formData || new FormData(form),
                        headers: {
                            Accept: 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                    });
                },

                async submitForm(event) {
                    const form = event.target;

                    try {
                        const res = await this.postForm(form);

                        if (res.status === 409) {
                            const result = await certicheckStorageConflict(res);

                            if (result.isConfirmed) {
                                const withConfirmation = new FormData(form);
                                withConfirmation.append('confirm_delete_oldest', '1');

                                const retry = await this.postForm(form, withConfirmation);

                                if (retry.status === 409) {
                                    await certicheckStorageConflict(retry);
                                    return;
                                }

                                this.followResponse(retry, form);
                                return;
                            }

                            window.dispatchEvent(new CustomEvent('open-manage-modal', {
                                detail: { needed: document.querySelectorAll('input[name="sites[]"]:not(:disabled):checked').length },
                            }));
                            return;
                        }

                        this.followResponse(res, form);
                    } catch (e) {
                        console.error('Error enviando la consulta:', e);
                        form.submit();
                    }
                },

                followResponse(res, form) {
                    if (res.status === 422) {
                        this.handleValidationErrors(res, form);

                        return;
                    }

                    if (res.redirected) {
                        window.location.href = res.url;
                        return;
                    }

                    if (res.ok) {
                        window.location.href = res.url || form.action;
                        return;
                    }

                    window.location.href = res.url || form.action;
                },

                async handleValidationErrors(res, form) {
                    const data = await res.json().catch(() => ({}));
                    const errors = data.errors || {};

                    this.errors = Object.fromEntries(
                        Object.entries(errors).map(([field, messages]) => [field, messages[0]]),
                    );

                    const first = Object.keys(this.errors)[0];

                    if (! first) {
                        return;
                    }

                    const fieldName = first === 'sites' || first.startsWith('sites.')
                        ? 'sites[]'
                        : first;

                    const input = form.querySelector(`[name="${fieldName}"]`);

                    if (input && input.offsetParent !== null) {
                        input.scrollIntoView({ behavior: 'smooth', block: 'center' });
                        input.focus({ preventScroll: true });
                    }
                },
            };
        }
    </script>
</x-app-layout>