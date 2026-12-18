<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Открыть дашборд человеку (по точной почте) или роли целиком, на просмотр или на правку.
 */
final class DashboardShareRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'type' => ['required', 'in:user,role'],
            'email' => ['required_if:type,user', 'nullable', 'email', 'max:255'],
            'role_name' => ['required_if:type,role', 'nullable', 'string', 'max:64'],
            'can_edit' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'type.required' => 'Выберите, кому открыть дашборд: человеку или роли.',
            'type.in' => 'Выберите, кому открыть дашборд: человеку или роли.',
            'email.required_if' => 'Укажите почту человека.',
            'email.email' => 'Почта указана неверно.',
            'role_name.required_if' => 'Выберите роль.',
        ];
    }
}
