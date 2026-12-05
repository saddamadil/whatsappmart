<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class LoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email:rfc', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
            'remember' => ['sometimes', 'boolean'],
        ];
    }

    /** Throttle key: one email from one IP. A second, IP-wide limit sits on the route. */
    public function throttleKey(): string
    {
        return 'login:'.mb_strtolower((string) $this->input('email')).'|'.$this->ip();
    }
}
