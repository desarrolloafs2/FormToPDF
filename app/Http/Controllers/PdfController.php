<?php

namespace App\Http\Controllers;

use App\Services\CompanyService;
use App\Services\ImageManagerService;
use App\Services\PdfGeneratorService;
use App\Services\SharepointUploaderService;
use App\Services\Contracts\PdfFormFormatterInterface;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Storage;

class PdfController extends Controller
{
    public function generate(FormRequest $request, PdfFormFormatterInterface $formatter, string $type)
    {
        try {
            $requestData = $request->except('signature');
            Log::info('[PdfController] Request recibida', $requestData);

            if (!array_key_exists($type, config('pdf.types'))) {
                abort(404, 'Tipo de formulario no válido');
            }

            $formRequestClass = config("forms.types.$type.request");

            $pdfService = new PdfGeneratorService($type);

            $request = App::make($formRequestClass);
            $request->setContainer(app())->setRedirector(app('redirect'));
            $request->validateResolved();

            $participant = $request->validated();

            $companyInfo = null;
            if (!empty($participant['cif']) && !empty($participant['company'])) {
                $companyInfo = CompanyService::getCompanyInfo($participant['cif'], $participant['company']);
            }

            $formData = $formatter->format($participant, $companyInfo);
            $generatedPdfName = $pdfService->generateFilledPdf($formData);

            if (!$generatedPdfName) {
                Log::error('Error al generar el PDF relleno', ['participant' => $participant, 'formData' => $formData]);
                return $this->errorPage();
            }

            $signaturePath = ImageManagerService::uploadImage($participant['signature']);
            if (!$signaturePath) {
                Log::error('Error al subir la firma', ['participant' => $participant]);
                $pdfService->deletePdf('generated', $generatedPdfName);
                return $this->errorPage();
            }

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
                Log::error('Error al firmar el PDF', ['generatedPdf' => $generatedPdfName, 'signatureImage' => $signaturePath]);
                $pdfService->deletePdf('generated', $generatedPdfName);
                ImageManagerService::deleteImage($signaturePath);
                return $this->errorPage();
            }

            // Subida a SharePoint (solo en producción)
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
                    Log::error('Error al subir PDF a SharePoint', ['pdf' => $signedPdfName, 'exception' => $e->getMessage()]);
                }
            }

            $pdfService->deletePdf('generated', $generatedPdfName);
            ImageManagerService::deleteImage($signaturePath);

            $signedPdfPath = storage_path("app/pdf/signed/{$signedPdfName}");
            if (!file_exists($signedPdfPath)) {
                Log::error('PDF firmado no encontrado', ['path' => $signedPdfPath]);
                return $this->errorPage();
            }

            $redirectUrl = 'https://grupoafs.com/gracias-por-preinscribirte/';

            // Retorna HTML que descarga y redirige sin vista extra
            $html = <<<HTML
            <!DOCTYPE html>
            <html lang="es">
            <head>
                <meta charset="UTF-8">
                <title>Descargando PDF...</title>
            </head>
            <body>
                <p>Generando PDF...</p>
                <script>
                    const link = document.createElement('a');
                    link.href = "data:application/pdf;base64,{$this->base64EncodeFile($signedPdfPath)}";
                    link.download = "{$signedPdfName}";
                    document.body.appendChild(link);
                    link.click();

                    setTimeout(() => {
                        window.location.href = "{$redirectUrl}";
                    }, 1000);
                </script>
            </body>
            </html>
            HTML;

            return response($html, 200)
                ->header('Content-Type', 'text/html');

        } catch (\Throwable $e) {
            Log::error('Excepción en PdfController@generate', ['exception' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            return $this->errorPage();
        }
    }

    protected function errorPage()
    {
        return response('<h1>Ha ocurrido un error inesperado.</h1>', 500);
    }

    protected function base64EncodeFile($filePath)
    {
        return base64_encode(file_get_contents($filePath));
    }
}
