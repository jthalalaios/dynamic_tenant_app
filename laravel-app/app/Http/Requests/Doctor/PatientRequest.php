<?php

namespace App\Http\Requests\Doctor;

use App\Http\Requests\ApiRequest;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Validation\Validator;

class PatientRequest extends ApiRequest
{
    /** Resolved once in after(), reused by payload() */
    private ?User $account = null;

    public function rules(): array
    {
        $required = $this->isMethod('POST') ? 'required' : 'sometimes';

        return [
            'first_name' => [$required, 'string', 'max:80'],
            'last_name' => [$required, 'string', 'max:80'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'date_of_birth' => ['sometimes', 'nullable', 'date', 'before_or_equal:today'],
            'gender' => ['sometimes', 'nullable', 'in:female,male,other'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            // Link the record to a member account of this clinic (patient self-service); null unlinks.
            // By email, so front-desk staff need no access to the team directory.
            'account_email' => ['sometimes', 'nullable', 'email', 'max:255'],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator) {
            $email = $this->input('account_email');

            if (! is_string($email) || $email === '' || $validator->errors()->has('account_email')) {
                return;
            }

            // Exact match, like sign-in (served by the unique email index). Users are tenant scoped:
            // an account of another workspace is "not found", never linked
            $this->account = User::query()->where('email', $email)->first(['id', 'tenant_id', 'name', 'email']);

            if ($this->account === null) {
                $validator->errors()->add('account_email', __('messages.patient_account_not_found'));

                return;
            }

            $current = $this->route('patient');
            $taken = Patient::query()->withTrashed()
                ->where('user_id', $this->account->id)
                ->when($current instanceof Patient, fn ($q) => $q->whereKeyNot($current->getKey()))
                ->exists();

            if ($taken) {
                $validator->errors()->add('account_email', __('messages.patient_account_taken'));
            }
        }];
    }

    /**
     * Validated attributes plus `user_id` when the request links or unlinks an account.
     * Callers assign user_id explicitly (forceFill): it is not mass assignable.
     */
    public function payload(): array
    {
        $data = $this->validated();

        if (array_key_exists('account_email', $data)) {
            $data['user_id'] = $this->account?->id;
            unset($data['account_email']);
        }

        return $data;
    }
}
