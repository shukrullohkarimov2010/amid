<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Переименование дашборда: версий не создаёт, состав виджетов от названия не зависит.
 */
final class DashboardRenameRequest extends FormRequest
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
            'title' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'title.required' => 'Название не может быть пустым.',
            'title.max' => 'Название слишком длинное: не больше 160 знаков.',
            'description.max' => 'Описание слишком длинное: не больше 2000 знаков.',
        ];
    }
}
