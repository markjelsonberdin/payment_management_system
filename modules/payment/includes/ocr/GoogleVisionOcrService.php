<?php
declare(strict_types=1);

use Google\Cloud\Vision\V1\ImageAnnotatorClient;
use Google\Auth\Credentials\ServiceAccountCredentials;
use Google\Auth\HttpHandler\HttpHandlerFactory;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\BadResponseException;
use Psr\Http\Client\NetworkExceptionInterface;
require_once __DIR__ . '/OcrTextProviderInterface.php';

final class GoogleVisionOcrException extends RuntimeException
{
    public function __construct(public readonly string $category, ?Throwable $previous = null)
    {
        parent::__construct($category, 0, $previous);
    }
}

final class GoogleVisionOcrService implements OcrTextProviderInterface
{
    public const FEATURE = 'DOCUMENT_TEXT_DETECTION';

    /** @return array{status:string,path_configured:bool,readable:bool,project_configured:bool,protected_location:bool} */
    public function configurationStatus(): array
    {
        $credential = trim((string) getenv('GOOGLE_APPLICATION_CREDENTIALS'));
        $project = trim((string) getenv('GOOGLE_CLOUD_PROJECT'));
        $inline = $this->decodeInlineCredential($credential);
        $safe = $credential !== '' && $this->isAbsolutePath($credential) && !$this->isInsidePublicApplication($credential);
        $decoded = $inline;
        if ($decoded === null && $safe && is_file($credential) && is_readable($credential)) {
            $json = @file_get_contents($credential);
            $decoded = is_string($json) ? $this->decodeInlineCredential($json) : null;
        }
        $readable = $decoded !== null;
        return [
            'status' => $readable && $project !== '' ? 'CONFIGURED' : 'NOT_CONFIGURED',
            'path_configured' => $credential !== '',
            'readable' => $readable,
            'project_configured' => $project !== '',
            'protected_location' => $inline !== null || $safe,
        ];
    }

    /** Non-billable OAuth token acquisition; never calls Vision document detection. */
    /** @return array{status:string,authenticated:bool,error_category:string,provider_http_status:?int,failure_class:?string} */
    public function nonBillableAuthenticationStatus(?string $correlationId = null): array
    {
        try {
            $decoded = $this->resolveCredential();
            if ($decoded === null) return ['status'=>'NOT_CONFIGURED','authenticated'=>false,'error_category'=>'CONFIGURATION_ERROR'];
            $environmentProject = trim((string) getenv('GOOGLE_CLOUD_PROJECT'));
            $credentialProject = trim((string) ($decoded['project_id'] ?? ''));
            if ($environmentProject === '' || $credentialProject === '' || !hash_equals($environmentProject, $credentialProject)) {
                return ['status'=>'FAILED','authenticated'=>false,'error_category'=>'CONFIGURATION_MISMATCH'];
            }
            $credentials = new ServiceAccountCredentials(['https://www.googleapis.com/auth/cloud-platform'], $decoded);
            // Bound this non-billable token request so a blocked web worker cannot hang indefinitely.
            $httpHandler = HttpHandlerFactory::build(new Client(['connect_timeout' => 5, 'timeout' => 15]), false);
            $token = $credentials->fetchAuthToken($httpHandler);
            $authenticated = is_array($token) && isset($token['access_token']) && is_string($token['access_token']) && $token['access_token'] !== '';
            return ['status'=>$authenticated?'AUTHENTICATED':'FAILED','authenticated'=>$authenticated,'error_category'=>$authenticated?'NONE':'AUTHENTICATION_REJECTED','provider_http_status'=>null,'failure_class'=>null];
        } catch (Throwable $exception) {
            $category = $this->classifyAuthenticationFailure($exception);
            $httpStatus = null;
            $chain = [];
            for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
                $chain[] = get_class($current);
                if ($httpStatus === null && $current instanceof BadResponseException) {
                    $response = $current->getResponse();
                    $httpStatus = $response?->getStatusCode();
                }
            }
            // Log only diagnostic metadata. Never log exception messages, response bodies,
            // OAuth tokens, service-account JSON, or private-key material.
            $safeContext = [
                'event' => 'google_ocr_oauth_failure',
                'correlation_id' => is_string($correlationId) && preg_match('/^[a-f0-9-]{16,64}$/i', $correlationId) ? $correlationId : null,
                'category' => $category,
                'provider_http_status' => $httpStatus,
                'exception_chain' => $chain,
            ];
            error_log('Google OCR OAuth diagnostic: ' . json_encode($safeContext, JSON_INVALID_UTF8_SUBSTITUTE));
            return ['status'=>'FAILED','authenticated'=>false,'error_category'=>$category,'provider_http_status'=>$httpStatus,'failure_class'=>get_class($exception)];
        }
    }

    /** Map OAuth failures to safe categories; exception text is inspected only in memory. */
    private function classifyAuthenticationFailure(Throwable $exception): string
    {
        $messages = [];
        $hasNetworkException = false;
        $rejected = false;
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            $messages[] = strtolower($current->getMessage());
            $hasNetworkException = $hasNetworkException || $current instanceof NetworkExceptionInterface;
            if ($current instanceof BadResponseException) {
                $response = $current->getResponse();
                $rejected = $rejected || ($response !== null && $response->getStatusCode() >= 400 && $response->getStatusCode() < 500);
            }
        }
        $message = implode("\n", $messages);
        // Checked first: this library error contains the word OpenSSL, which is not a connection problem.
        if (preg_match('/(?:unable to validate key|openssl unable to sign|could not be coerced|private key)/i', $message) === 1) {
            return 'PRIVATE_KEY_INVALID';
        }
        if (preg_match('/(?:curl error\s+(?:35|51|58|60|64|66)\b|\bssl\b|\btls\b|certificate|cert verify|ca bundle|local issuer)/i', $message) === 1) {
            return 'TLS_CA_ERROR';
        }
        if (preg_match('/(?:curl error\s+28\b|timed?\s*out|timeout|deadline)/i', $message) === 1) {
            return 'TIMEOUT';
        }
        if ($rejected || preg_match('/(?:invalid_grant|invalid_client|unauthorized_client|invalid_scope)/i', $message) === 1) {
            return 'AUTHENTICATION_REJECTED';
        }
        if ($hasNetworkException || preg_match('/(?:could not resolve|name or service not known|connection refused|network is unreachable|failed to connect|network error)/i', $message) === 1) {
            return 'NETWORK_ERROR';
        }
        return 'OAUTH_ENDPOINT_ERROR';
    }

    public function projectIdentityMatches(string $expectedProject): bool
    {
        $expectedProject = trim($expectedProject);
        $environmentProject = trim((string) getenv('GOOGLE_CLOUD_PROJECT'));
        if ($expectedProject === '' || $environmentProject === '' || !hash_equals($expectedProject, $environmentProject)) return false;
        $decoded = $this->resolveCredential();
        $credentialProject = is_array($decoded) ? trim((string) ($decoded['project_id'] ?? '')) : '';
        return $credentialProject !== '' && hash_equals($expectedProject, $credentialProject);
    }

    /** Return a non-reversible provider-capability marker without exposing credential material.
     * The enabled switch and application quota are deliberately excluded: they gate whether
     * a scan may start, but do not change Vision API capability and would make readiness
     * depend circularly on enabling scans. Project, runtime identity, feature mode, and
     * service-account/key identity invalidate prior evidence when they change.
     */
    public function configurationFingerprint(string $expectedProject, string $mode, int $monthlyLimit, bool $enabled = false): ?string
    {
        $decoded = $this->resolveCredential();
        if ($decoded === null) return null;
        $identity = [
            trim($expectedProject),
            trim((string) getenv('GOOGLE_CLOUD_PROJECT')),
            strtoupper(trim($mode)),
            trim((string) ($decoded['project_id'] ?? '')),
            trim((string) ($decoded['client_email'] ?? '')),
            trim((string) ($decoded['private_key_id'] ?? '')),
        ];
        return hash('sha256', implode("\0", $identity));
    }

    /** @return array{raw_text:?string,provider:string,feature:string} */
    public function extractDocumentText(string $imageBytes): array
    {
        if ($imageBytes === '') throw new GoogleVisionOcrException('INVALID_IMAGE');
        $status = $this->configurationStatus();
        if ($status['status'] !== 'CONFIGURED') throw new GoogleVisionOcrException('CONFIGURATION_ERROR');
        try {
            $credential = trim((string) getenv('GOOGLE_APPLICATION_CREDENTIALS'));
            $inline = $this->decodeInlineCredential($credential);
            $options = $inline === null ? [] : ['credentials' => $inline];
            $client = new ImageAnnotatorClient($options);
            try {
                $response = $client->documentTextDetection($imageBytes);
                $error = $response->getError();
                if ($error && $error->getCode() !== 0) throw new GoogleVisionOcrException('PROVIDER_ERROR');
                $annotation = $response->getFullTextAnnotation();
                $text = $annotation ? trim((string) $annotation->getText()) : '';
                return ['raw_text' => $text !== '' ? $text : null, 'provider' => 'google_cloud_vision', 'feature' => self::FEATURE];
            } finally {
                $client->close();
            }
        } catch (GoogleVisionOcrException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            $message = strtolower($exception->getMessage());
            $category = str_contains($message, 'credential') || str_contains($message, 'unauth') ? 'AUTHENTICATION_FAILED'
                : (str_contains($message, 'disabled') || str_contains($message, 'permission') ? 'API_DISABLED'
                : (str_contains($message, 'timeout') || str_contains($message, 'deadline') ? 'TIMEOUT' : 'NETWORK_OR_PROVIDER_ERROR'));
            throw new GoogleVisionOcrException($category, $exception);
        }
    }

    /** @return array<string,mixed>|null */
    private function resolveCredential(): ?array
    {
        $credential = trim((string) getenv('GOOGLE_APPLICATION_CREDENTIALS'));
        $decoded = $this->decodeInlineCredential($credential);
        if ($decoded !== null) return $decoded;
        if (!$this->isAbsolutePath($credential) || $this->isInsidePublicApplication($credential) || !is_readable($credential)) return null;
        $json = file_get_contents($credential);
        return is_string($json) ? $this->decodeInlineCredential($json) : null;
    }

    private function isInsidePublicApplication(string $path): bool
    {
        $applicationRoot = defined('ROOT_PATH') ? ROOT_PATH : dirname(__DIR__, 4);
        $root = realpath($applicationRoot) ?: $applicationRoot;
        $candidate = realpath($path) ?: $path;
        return str_starts_with(strtolower(str_replace('\\', '/', $candidate)), rtrim(strtolower(str_replace('\\', '/', $root)), '/') . '/');
    }

    /** @return array<string,mixed>|null */
    private function decodeInlineCredential(string $credential): ?array
    {
        if ($credential === '' || !str_starts_with(ltrim($credential), '{')) return null;
        try {
            $decoded = json_decode($credential, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        if (!is_array($decoded)) return null;
        foreach (['type', 'project_id', 'private_key', 'client_email'] as $key) {
            if (!isset($decoded[$key]) || !is_string($decoded[$key]) || trim($decoded[$key]) === '') return null;
        }
        return $decoded['type'] === 'service_account' ? $decoded : null;
    }

    private function isAbsolutePath(string $path): bool
    {
        return preg_match('/^(?:[A-Za-z]:[\\\\\/]|[\\\\\/]{2}|\/)/', $path) === 1;
    }
}

