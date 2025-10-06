<?php

namespace App\Http\Controllers;

use App\Services\CompanyService;
use App\Services\ImageManagerService;
use App\Services\PdfGeneratorService;
use App\Services\SharepointUploaderService;
use App\Services\Contracts\PdfFormFormatterInterface;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Storage;

class PdfController extends Controller
{
    public function generate(FormRequest $request, PdfFormFormatterInterface $formatter, string $type)
    {
        try {
            // Log de la request completa, excluyendo la firma si existe
            $requestData = $request->except('signature');
            Log::info('[PdfController] Request recibida', $requestData);

        // Validamos que el tipo esté registrado en el config/pdf.php
            if (!array_key_exists($type, config('pdf.types'))) {
                abort(404, 'Tipo de formulario no válido');
            }

            $formRequestClass = config("forms.types.$type.request");

        // Creamos manualmente el servicio con el tipo
            $pdfService = new PdfGeneratorService($type);

        // Crea la instancia del FormRequest y ejecuta la validación
            $request = App::make($formRequestClass);
            $request->setContainer(app())->setRedirector(app('redirect'));
            $request->validateResolved();
        // Validación y recopilación de datos
            $participant = $request->validated();


            $companyInfo = null;
            if (!empty($participant['cif']) && !empty($participant['company'])) {
                $companyInfo = CompanyService::getCompanyInfo($participant['cif'], $participant['company']);
            }

            // Formateamos los datos y generamos el PDF
            $formData = $formatter->format($participant, $companyInfo);
            $generatedPdfName = $pdfService->generateFilledPdf($formData);

            if (!$generatedPdfName) {
                Log::error('Error al generar el PDF relleno', [
                    'participant' => $participant,
                    'formData' => $formData,
                ]);
                return $this->errorRedirect();
            }

            // Firma
            $signaturePath = ImageManagerService::uploadImage($participant['signature']);
            if (!$signaturePath) {
                Log::error('Error al subir la imagen de firma', ['participant' => $participant]);
                $pdfService->deletePdf('generated', $generatedPdfName);
                return $this->errorRedirect();
            }

            // Coordenadas de la firma
            $coords = config("pdf.types.$type.signature_coords");

            $signedPdfName = $pdfService->addSignatureToPdf(
                $generatedPdfName,
                $signaturePath,
                $coords['x'],
                $coords['y'],
                $coords['width'],
                null
            );

            if (!$signedPdfName) {
                Log::error('Error al firmar el PDF', [
                    'generatedPdf' => $generatedPdfName,
                    'signatureImage' => $signaturePath,
                ]);
                $pdfService->deletePdf('generated', $generatedPdfName);
                ImageManagerService::deleteImage($signaturePath);
                return $this->errorRedirect();
            }

            // Subida a SharePoint
            if (!App::environment(['local', 'testing'])) {
                try {
                    SharepointUploaderService::uploadPdf(
                        $signedPdfName,
                        $participant['nif'],
                        $participant['name'],
                        $participant['firstSurname'],
                        config("pdf.types.$type.upload_path")
                    );
                } catch (\Throwable $e) {
                    Log::error('Error al subir PDF a SharePoint', [
                        'pdf' => $signedPdfName,
                        'exception' => $e->getMessage()
                    ]);
                }
            } else {
                Log::info('SharePoint upload skipped due to local/testing environment.', [
                    'pdf' => $signedPdfName
                ]);
            }

            // Limpieza del PDF generado (no eliminamos el firmado que se descargará)
            $pdfService->deletePdf('generated', $generatedPdfName);
            ImageManagerService::deleteImage($signaturePath);

            // Descargar el PDF firmado
            $signedPdfPath = storage_path("app/pdf/signed/{$signedPdfName}");
            if (!file_exists($signedPdfPath)) {
                Log::error('PDF firmado no encontrado para descarga', ['path' => $signedPdfPath]);
                return $this->errorRedirect();
            }

            return response()->download($signedPdfPath, $signedPdfName, [
                'Content-Type' => 'application/pdf',
            ]);

        } catch (\Throwable $e) {
            Log::error('Excepción en PdfController@generate', [
                'exception' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return $this->errorRedirect();
        }
    }

    /* protected function errorRedirect(): RedirectResponse
    {
        return redirect()->back()
            ->withErrors([
                'general' => 'Ha ocurrido un error inesperado. Por favor, inténtelo de nuevo más tarde. Si el problema persiste, póngase en contacto con nosotros.'
            ])
            ->withInput();
    } */
}
