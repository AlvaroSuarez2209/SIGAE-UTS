<?php

namespace App\Http\Controllers\Exemption;

use App\Http\Controllers\Controller;
use App\Models\ExemptionRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Mismo patrón que DeliverableReferenceFileDownloadController/
 * Evidence\EvidenceFileDownloadController: sin URL pública, toda descarga
 * pasa por aquí y verifica permisos (RF22) en cada solicitud vía
 * ExemptionRequestPolicy::view(). También la misma verificación de
 * existencia física — el disco de Render es efímero.
 */
class ExemptionRequestSupportDownloadController extends Controller
{
    public function __invoke(ExemptionRequest $exemptionRequest): StreamedResponse
    {
        Gate::authorize('view', $exemptionRequest);

        if (! $exemptionRequest->hasSupport() || ! $exemptionRequest->supportExistsOnDisk()) {
            Log::warning('Descarga de soporte de exemption_request con archivo físico faltante', ['exemption_request_id' => $exemptionRequest->id]);

            abort(404, 'El archivo ya no está disponible. Es posible que se haya perdido tras un reinicio del servidor.');
        }

        return $exemptionRequest->disk()->download(
            $exemptionRequest->support_disk_path,
            $exemptionRequest->support_original_name
        );
    }
}
