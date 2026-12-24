<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online\SwissUid;

use DOMDocument;
use DOMElement;
use DOMXPath;
use SensitiveParameter;
use Stdnum\CH\Uid;
use Stdnum\CH\Vat;
use Stdnum\Online\Internal\RedactsDebugInfo;
use Stdnum\Online\Outcome;
use Stdnum\Online\Transport;
use Stdnum\Online\VerificationResult;
use Stdnum\Online\VerificationVerdict;

/** BFS UID PublicServices. Coordinate both operations within the shared 20 requests/minute. */
final readonly class SwissUidClient
{
    use RedactsDebugInfo;

    private const SOURCE = 'BFS UID PublicServices 5.0';
    private const SOAP = 'http://schemas.xmlsoap.org/soap/envelope/';
    private const UID = 'http://www.uid.admin.ch/xmlns/uid-wse';

    public function __construct(#[SensitiveParameter] private Transport $transport)
    {
    }

    /**
     * Check UID assignment, including historical assignments to closed organizations.
     *
     * @param bool $institutional Pass true only for a known organization. False returns OutOfScope without sending a request.
     */
    public function verifyAssignment(#[SensitiveParameter] Uid $number, #[SensitiveParameter] bool $institutional): VerificationResult
    {
        return $this->verify($number, $institutional);
    }

    /**
     * Check active VAT registration for the declared number. The holder's enterprise UID can differ.
     *
     * @param bool $institutional Pass true only for a known organization. False returns OutOfScope without sending a request.
     */
    public function verifyVat(#[SensitiveParameter] Vat $number, #[SensitiveParameter] bool $institutional): VerificationResult
    {
        return $this->verify($number, $institutional);
    }

    private function verify(#[SensitiveParameter] Uid|Vat $number, #[SensitiveParameter] bool $institutional): VerificationResult
    {
        if (! $institutional) {
            return VerificationResult::fromResponse($this->transport->reject(self::SOURCE, Outcome::OutOfScope));
        }
        if (! extension_loaded('dom') || libxml_get_errors() !== []) {
            return VerificationResult::fromResponse($this->transport->reject(self::SOURCE, Outcome::ConfigurationError));
        }

        [$method, $field, $uid] = $number instanceof Vat
            ? ['ValidateVatNumber', 'vatNumber', $number->toUid()->compact()]
            : ['ValidateUID', 'uid', $number->compact()];

        // The BFS interface specification gives this unseparated form for vatNumber (section 4.1.5).
        // It describes uid only as a string, so the same form is used there.
        $body = '<s:Envelope xmlns:s="'.self::SOAP.'"><s:Body>'
            .'<'.$method.' xmlns="'.self::UID.'"><'.$field.'>'.$uid.'</'.$field.'></'.$method.'>'
            .'</s:Body></s:Envelope>';

        $reply = $this->transport->xml(
            self::SOURCE,
            'https://www.uid-wse.admin.ch/V5.0/PublicServices.svc',
            static fn (#[SensitiveParameter] string $xml): VerificationVerdict|Outcome => self::parse($xml, $method),
            65536,
            ['SOAPAction' => '"'.self::UID.'/IPublicServices/'.$method.'"'],
            $body,
            // SOAP 1.1 faults can arrive with HTTP 500. Ignore verdicts on that path.
            signal: static function (int $status, #[SensitiveParameter] ?string $xml) use ($method): ?Outcome {
                $fault = $status === 500 && $xml !== null ? self::parse($xml, $method) : null;

                return in_array($fault, [Outcome::Throttled, Outcome::ServiceError, Outcome::ConfigurationError], true) ? $fault : null;
            },
        );

        return VerificationResult::fromResponse($reply);
    }

    private static function parse(#[SensitiveParameter] string $xml, string $method): VerificationVerdict|Outcome
    {
        // Accept UTF-8 only. Reject DTDs before parsing and never load or substitute entities.
        if ($xml === '' || str_contains($xml, "\0") || preg_match('//u', $xml) !== 1 || str_contains($xml, '<!')
            || preg_match('/<\?xml\b[^?]*\bencoding\s*=\s*["\'](?!utf-8["\'])/i', $xml)) {
            return Outcome::Malformed;
        }
        // The HTTP client may itself use libxml. Its queued errors cannot be restored once cleared.
        if (libxml_get_errors() !== []) {
            return Outcome::ConfigurationError;
        }
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            // loadXML can recover from invalid namespace declarations while reporting an error.
            if (! $document->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS) || libxml_get_errors() !== []) {
                return Outcome::Malformed;
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $path = new DOMXPath($document, false);
        $path->registerNamespace('s', self::SOAP);
        $path->registerNamespace('u', self::UID);
        $path->registerNamespace('b', self::UID.'-shared/2');

        // Demand one body, one operation and one scalar result in the WSDL namespaces.
        // Optional header entries carry no verdict. SOAP 1.1 forbids ignoring a mandatory one.
        $body = '/s:Envelope[count(node())=1 or (count(node())=2 and node()[1][self::s:Header'
            .' and not(*[@s:mustUnderstand and @s:mustUnderstand!="0" and @s:mustUnderstand!="false"])])]'
            .'/s:Body[count(node())=1]';
        if ($path->evaluate("boolean($body/s:Fault)")) {
            $quota = "$body/s:Fault/detail/u:businessFault/b:error[normalize-space()='Request_limit_exceeded']";

            return $path->evaluate("boolean($quota)") ? Outcome::Throttled : Outcome::ServiceError;
        }
        $result = $path->query(
            $body.'/u:'.$method.'Response[count(node())=1]/u:'.$method.'Result[not(@*) and count(node())=1 and text()]',
        );
        $element = $result === false ? null : $result->item(0);

        return match ($element instanceof DOMElement ? trim($element->textContent) : null) {
            'true', '1' => VerificationVerdict::Positive,
            'false', '0' => VerificationVerdict::Negative,
            default => Outcome::Malformed,
        };
    }
}
