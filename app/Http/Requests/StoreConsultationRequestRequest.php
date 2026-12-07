<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StoreConsultationRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->hasRole('abogado') && $this->user()->hasActiveSubscription();
    }

    protected function failedValidation(Validator $validator): void
    {
        if (! $this->expectsJson()) {
            parent::failedValidation($validator);

            return;
        }

        throw new ValidationException(
            $validator,
            response()->json([
                'message' => 'Los datos enviados no son válidos.',
                'errors' => $validator->errors()->toArray(),
            ], 422),
            $this->errorBag,
        );
    }

    protected function prepareForValidation(): void
    {
        $personType = $this->input('person_type') ?: 'natural';

        $merge = ['person_type' => $personType];

        if ($personType === 'juridica') {
            $documentNumber = $this->input('document_number');

            $merge['document_type'] = 'NIT';
            $merge['document_number'] = is_scalar($documentNumber)
                ? preg_replace('/\D/', '', (string) $documentNumber)
                : $documentNumber;
            $merge['full_name'] = null;
            $merge['issuance_date'] = null;
        }

        $this->merge($merge);
    }

    public function rules(): array
    {
        $isJuridica = $this->input('person_type') === 'juridica';

        return [
            'person_type' => ['required', 'in:natural,juridica'],
            'document_type' => $isJuridica
                ? ['required', Rule::in(['NIT'])]
                : ['required', 'in:CC,CE,PA,NIT'],
            'document_number' => $isJuridica
                ? ['required', 'string', 'regex:/^\d{10}$/']
                : ['required', 'string', 'max:30'],
            'full_name' => $isJuridica
                ? ['nullable']
                : ['nullable', 'string', 'max:255'],
            'company_name' => $isJuridica
                ? ['required', 'string', 'max:255']
                : ['nullable', 'string', 'max:255'],
            'issuance_date' => $isJuridica
                ? ['nullable']
                : [
                    'nullable',
                    'date_format:Y-m-d',
                    // Obligatoria solo si se pide RNMC y el documento es Cédula de Ciudadanía
                    'required_if:document_type,CC',
                ],
            'sites' => ['required', 'array', 'min:1'],
            'sites.*' => $isJuridica
                ? [Rule::in(['comptroller_legal', 'attorney_general'])]
                : [Rule::in(['comptroller', 'judicial_police', 'rnmc', 'attorney_general'])],
            'confirm_delete_oldest' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        if ($this->input('person_type') === 'juridica') {
            return [
                'document_number.regex' => 'El NIT debe tener 10 dígitos (9 del NIT más el dígito de verificación)',
                'company_name.required' => 'La razón social es obligatoria para personas jurídicas.',
                'sites.*.in' => 'El sitio seleccionado no es válido para persona jurídica.',
            ];
        }

        return [
            'sites.*.in' => 'El sitio seleccionado no es válido para persona natural.',
        ];
    }
}
