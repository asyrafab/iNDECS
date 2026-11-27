<?php

namespace App\Http\Requests;

use App\Models\Application;
use App\Services\Perancang\PkmDetailFields;
use Illuminate\Foundation\Http\FormRequest;

/** Workshop PRC-002: complete or correct a registered PKM's optional detail sections. */
class UpdatePkmDetailsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // route middleware perancang.permission:perancang.pkm.register
    }

    public function rules(): array
    {
        /** @var Application $application */
        $application = $this->route('application');

        return app(PkmDetailFields::class)->rules($application->pkm?->permission_category, $application->id);
    }

    public function attributes(): array
    {
        return app(PkmDetailFields::class)->attributes();
    }
}
