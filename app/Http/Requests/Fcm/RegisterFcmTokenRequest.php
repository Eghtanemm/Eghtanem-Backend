<?php

namespace App\Http\Requests\Fcm;

use App\Enums\DeviceType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RegisterFcmTokenRequest extends FormRequest
{
    /**
     * Ownership comes from the authenticated user, never from the payload.
     */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'token' => ['required', 'string', 'min:20', 'max:512', 'regex:/^\S+$/'],
            'device_id' => ['nullable', 'string', 'max:255'],
            'device_type' => ['nullable', Rule::enum(DeviceType::class)],
        ];
    }

    public function deviceType(): ?DeviceType
    {
        return $this->filled('device_type') ? DeviceType::from($this->string('device_type')->value()) : null;
    }
}
