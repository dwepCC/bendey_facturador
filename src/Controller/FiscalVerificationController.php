<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\FiscalDocumentRepository;
use App\Service\Fiscal\CdrNormalizer;
use App\Service\Fiscal\Verification\FiscalSunatVerifier;
use App\Service\Fiscal\Verification\VerificationApplyException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;

/**
 * «Verificar en SUNAT» — SOLO para el operador del panel del facturador.
 *
 * Vive bajo /dashboard (access_control exige ROLE_ADMIN con sesión) y NO bajo /api/v1/fiscal: allí
 * también entra el CLIENT_TOKEN de backend_go, y por sus proxies el tenant podría llegar a la acción.
 * El tenant no consulta ni cambia el estado fiscal; se entera por el webhook cuando el operador aplica.
 */
class FiscalVerificationController
{
    public function __construct(
        private readonly FiscalDocumentRepository $repo,
        private readonly FiscalSunatVerifier $verifier,
        private readonly Security $security,
    ) {
    }

    /** Consulta y devuelve lo que respondió SUNAT. No escribe nada. */
    #[Route('/dashboard/api/documents/{uuid}/verify', name: 'fiscal_panel_verify', methods: ['POST'])]
    public function verify(string $uuid, Request $request): JsonResponse
    {
        if (($denied = $this->guard($request)) !== null) {
            return $denied;
        }
        $doc = $this->repo->findOneBy(['documentUuid' => $uuid]);
        if ($doc === null) {
            return new JsonResponse(['error' => 'Documento no encontrado'], 404);
        }

        $result = $this->verifier->verify($doc);

        return new JsonResponse($result->toArray() + [
            'current_status' => $doc->getStatus(),
            'applicable_from_current' => in_array($doc->getStatus(), FiscalSunatVerifier::APPLICABLE_FROM, true),
        ]);
    }

    /**
     * Descarga el CDR que SUNAT tiene registrado para este comprobante SIN tocar su estado.
     *
     * Hace la MISMA consulta read-only que «Verificar» (billConsultService getStatusCdr / ValidaPSE
     * consultar) y transmite el .zip tal cual lo devolvió SUNAT; no escribe nada, no cambia el estado
     * ni dispara webhook. Útil cuando el operador quiere el CDR de evidencia sin reconciliar —por
     * ejemplo, un correlativo reusado cuyo CDR es de OTRO comprobante (no se debe aplicar, pero sí se
     * puede guardar como respaldo).
     */
    #[Route('/dashboard/api/documents/{uuid}/verify/cdr', name: 'fiscal_panel_verify_cdr', methods: ['POST'])]
    public function verifyCdr(string $uuid, Request $request): Response
    {
        if (($denied = $this->guard($request)) !== null) {
            return $denied;
        }
        $doc = $this->repo->findOneBy(['documentUuid' => $uuid]);
        if ($doc === null) {
            return new JsonResponse(['error' => 'Documento no encontrado'], 404);
        }

        $result = $this->verifier->verify($doc);
        if ($result->cdrZip === null || $result->cdrZip === '') {
            return new JsonResponse([
                'error' => 'SUNAT no entregó un CDR para este comprobante.',
                'verification' => $result->toArray(),
            ], 409);
        }

        $filename = 'R-' . CdrNormalizer::filenameBaseFromDocument($doc) . '.zip';
        $response = new Response($result->cdrZip);
        $response->headers->set('Content-Type', 'application/zip');
        $response->headers->set(
            'Content-Disposition',
            ResponseHeaderBag::DISPOSITION_ATTACHMENT . '; filename="' . $filename . '"'
        );

        return $response;
    }

    /** Aplica el resultado tras la confirmación del operador. Vuelve a consultar antes de escribir. */
    #[Route('/dashboard/api/documents/{uuid}/verify/apply', name: 'fiscal_panel_verify_apply', methods: ['POST'])]
    public function apply(string $uuid, Request $request): JsonResponse
    {
        if (($denied = $this->guard($request)) !== null) {
            return $denied;
        }
        $doc = $this->repo->findOneBy(['documentUuid' => $uuid]);
        if ($doc === null) {
            return new JsonResponse(['error' => 'Documento no encontrado'], 404);
        }
        $body = json_decode((string) $request->getContent(), true);
        $expected = is_array($body) ? (string) ($body['expected_outcome'] ?? '') : '';
        if ($expected === '') {
            return new JsonResponse(['error' => 'Falta expected_outcome (el resultado que vio el operador).'], 400);
        }

        $operator = (string) ($this->security->getUser()?->getUserIdentifier() ?? 'admin');
        try {
            $result = $this->verifier->apply($doc, $expected, $operator);
        } catch (VerificationApplyException $e) {
            return new JsonResponse(['error' => $e->getMessage(), 'verification' => $e->result?->toArray()], 409);
        }

        return new JsonResponse([
            'applied' => true,
            'status' => $doc->getStatus(),
            'sunat_code' => $doc->getSunatCode(),
            'sunat_message' => $doc->getSunatMessage(),
            'verification' => $result->toArray(),
        ]);
    }

    /**
     * Deshace una verificación manual: restaura el estado anterior guardado y re-avisa al tenant.
     * Para corregir sincronizaciones hechas con un CDR de otra fecha (reuso de correlativo).
     */
    #[Route('/dashboard/api/documents/{uuid}/verify/revert', name: 'fiscal_panel_verify_revert', methods: ['POST'])]
    public function revert(string $uuid, Request $request): JsonResponse
    {
        if (($denied = $this->guard($request)) !== null) {
            return $denied;
        }
        $doc = $this->repo->findOneBy(['documentUuid' => $uuid]);
        if ($doc === null) {
            return new JsonResponse(['error' => 'Documento no encontrado'], 404);
        }

        $operator = (string) ($this->security->getUser()?->getUserIdentifier() ?? 'admin');
        try {
            $this->verifier->revert($doc, $operator);
        } catch (VerificationApplyException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 409);
        }

        return new JsonResponse([
            'reverted' => true,
            'status' => $doc->getStatus(),
            'sunat_code' => $doc->getSunatCode(),
            'sunat_message' => $doc->getSunatMessage(),
        ]);
    }

    /**
     * Sesión de admin (ya la exige access_control, se revisa igual) y una cabecera propia del panel:
     * un formulario de otro sitio no puede enviarla, así que un POST cruzado no dispara la acción.
     */
    private function guard(Request $request): ?JsonResponse
    {
        if (!$this->security->isGranted('ROLE_ADMIN')) {
            return new JsonResponse(['error' => 'Solo el operador del panel del facturador.'], 403);
        }
        if ($request->headers->get('X-Fiscal-Panel') !== '1') {
            return new JsonResponse(['error' => 'Acción disponible solo desde el panel del facturador.'], 403);
        }

        return null;
    }
}
