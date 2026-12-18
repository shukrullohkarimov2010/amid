<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * «Сохранить в дашборд» из чата: готовая спецификация виджета (инструмент и аргументы запроса, как они были посчитаны)
 * и дашборд, куда её добавить, либо название нового дашборда.
 *
 * Содержимое спецификации проверяет WidgetSpec: неизвестные параметры отклоняются, а не отбрасываются молча.
 */
final class DashboardWidgetSaveRequest extends FormRequest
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
            'dashboard_id' => ['nullable', 'integer'],
            'new_title' => ['nullable', 'required_without:dashboard_id', 'string', 'max:160'],
            'widget' => ['required', 'array'],
            'widget.title' => ['nullable', 'string', 'max:160'],
            'widget.tool' => ['nullable', 'string', 'max:64'],
            'widget.arguments' => ['required', 'array'],
            'widget.chart_type' => ['nullable', 'string', 'max:16'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'new_title.required_without' => 'Выберите дашборд или назовите новый.',
            'widget.required' => 'Не передан виджет.',
            'widget.arguments.required' => 'У виджета не указан запрос.',
        ];
    }
}
