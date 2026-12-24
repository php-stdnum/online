<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Tests\Online;

use DOMDocument;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Stdnum\CH\Uid;
use Stdnum\CH\Vat;
use Stdnum\Online\Outcome;
use Stdnum\Online\SwissUid\SwissUidClient;
use Stdnum\Online\Transport;
use Stdnum\Online\VerificationVerdict;

// Synthetic SOAP 1.1 envelopes from UID PublicServices V5.0 WSDL, BFS §§4.1.4–5 and 7.2.
function swissEnvelope(string $content): string
{
    return '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/" xmlns:u="http://www.uid.admin.ch/xmlns/uid-wse">'
        .'<s:Body>'.$content.'</s:Body></s:Envelope>';
}

function swissResponse(string $value, string $method = 'ValidateUID'): string
{
    return swissEnvelope("<u:{$method}Response><u:{$method}Result>{$value}</u:{$method}Result></u:{$method}Response>");
}

it('keeps UID assignment separate from active VAT registration even for a negative verdict', function (bool $vat, string $literal, bool $verdict) {
    $method = $vat ? 'ValidateVatNumber' : 'ValidateUID';
    $field = $vat ? 'vatNumber' : 'uid';
    $http = new FakeHttp('<?xml version="1.0" encoding="UTF-8"?>'.swissResponse($literal, $method));
    $registry = new SwissUidClient($http->transport());
    expect($http->requests)->toBe([]);
    $result = $vat
        ? $registry->verifyVat(new Vat('CHE-123.456.788 TVA'), institutional: true)
        : $registry->verifyAssignment(new Uid('CHE-123.456.788'), institutional: true);

    $request = $http->requests[0];
    $ns = 'http://www.uid.admin.ch/xmlns/uid-wse';
    expect($http->requests)->toHaveCount(1)
        ->and($request->getMethod())->toBe('POST')
        ->and((string) $request->getUri())->toBe('https://www.uid-wse.admin.ch/V5.0/PublicServices.svc')
        ->and($request->getHeaderLine('SOAPAction'))->toBe('"'.$ns.'/IPublicServices/'.$method.'"')
        ->and($request->getHeaderLine('Content-Type'))->toBe('text/xml; charset=utf-8')
        ->and($request->getHeaderLine('Accept-Encoding'))->toBe('identity')
        ->and($request->getHeaderLine('Accept'))->toBe('text/xml')
        ->and((string) $request->getBody())->toBe(
            '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body>'
            .'<'.$method.' xmlns="'.$ns.'"><'.$field.'>CHE123456788</'.$field.'></'.$method.'>'
            .'</s:Body></s:Envelope>',
        )
        ->and($result->source)->toContain('BFS')
        ->and($result->reason)->toBeNull()
        ->and(serialize($result))->not->toContain('CHE123456788')
        ->and($result->verdict)->toBe($verdict ? VerificationVerdict::Positive : VerificationVerdict::Negative);
})->with([[false, 'true', true], [false, '0', false], [true, ' 1 ', true], [true, 'false', false]]);

it('declines either Swiss operation without a known institutional subject', function () {
    $http = new FakeHttp();
    $registry = new SwissUidClient($http->transport());
    expect($registry->verifyAssignment(new Uid('CHE123456788'), institutional: false)->reason)->toBe(Outcome::OutOfScope)
        ->and($registry->verifyVat(new Vat('CHE123456788IVA'), institutional: false)->reason)->toBe(Outcome::OutOfScope)
        ->and($http->requests)->toBe([]);
});

it('sends nothing if the SOAP stream factory is missing', function () {
    $http = new FakeHttp();
    $registry = new SwissUidClient(new Transport($http, new Psr17Factory()));
    expect($registry->verifyAssignment(new Uid('CHE123456788'), institutional: true)->reason->value)->toBe('configuration_error')
        ->and($http->requests)->toBe([]);
});

it('does not accept an invalid or mismatched SOAP body as a UID verdict', function (string $reply) {
    $http = new FakeHttp($reply);
    $result = (new SwissUidClient($http->transport()))->verifyAssignment(new Uid('CHE123456788'), institutional: true);
    expect($result->reason)->toBe(Outcome::Malformed)->and($result->verdict)->toBe(VerificationVerdict::Undetermined);
})->with([
    'empty' => '',
    'unclosed' => '<a>',
    'other envelope' => str_replace('http://schemas.xmlsoap.org/soap/envelope/', 'urn:other', swissResponse('true')),
    'other service' => str_replace('http://www.uid.admin.ch/xmlns/uid-wse', 'urn:other', swissResponse('true')),
    'other method' => swissResponse('true', 'ValidateVatNumber'),
    'other response' => str_replace('ValidateUIDResponse', 'ValidateVatNumberResponse', swissResponse('true')),
    'other result' => str_replace('ValidateUIDResult', 'ValidateVatNumberResult', swissResponse('true')),
    'bad boolean' => swissResponse('True'),
    'omitted' => swissEnvelope('<u:ValidateUIDResponse/>'),
    'nested result' => swissResponse('<u:inner>true</u:inner>'),
    'extra text' => str_replace('<s:Body>', '<s:Body>false', swissResponse('true')),
    'nil flag' => str_replace('<u:ValidateUIDResult>', '<u:ValidateUIDResult xmlns:i="http://www.w3.org/2001/XMLSchema-instance" i:nil="true">', swissResponse('true')),
    'duplicate body' => str_replace('</s:Body>', '</s:Body><s:Body/>', swissResponse('true')),
    'duplicate result' => swissResponse('true</u:ValidateUIDResult><u:ValidateUIDResult>false'),
    'fault and result' => str_replace('<s:Body>', '<s:Body><s:Fault/>', swissResponse('true')),
    'CDATA' => swissResponse('<![CDATA[true]]>'),
    'embedded comment' => swissResponse('tr<!-- -->ue'),
    'DTD' => '<!DOCTYPE s:Envelope>'.swissResponse('true'),
    'entity' => '<!DOCTYPE s:Envelope [<!ENTITY flag "true">]>'.swissResponse('&flag;'),
    'unsupported encoding' => '<?xml version="1.0" encoding="ISO-8859-1"?>'.swissResponse('true'),
    'embedded NUL' => swissResponse('true')."\0",
]);

it('distinguishes a SOAP quota fault from an ordinary fault or HTTP outage', function (int $code, string $error, string $outcome) {
    $fault = swissEnvelope(
        '<s:Fault><faultcode>s:Server</faultcode><faultstring>OMITTED</faultstring><detail>'
        .'<u:businessFault xmlns:b="http://www.uid.admin.ch/xmlns/uid-wse-shared/2"><b:error>'.$error.'</b:error>'
        .'<b:errorDetail>OMITTED</b:errorDetail></u:businessFault></detail></s:Fault>',
    );
    $http = new FakeHttp(new Response($code, ['Retry-After' => '60'], $fault));
    $result = (new SwissUidClient($http->transport()))->verifyAssignment(new Uid('CHE123456788'), institutional: true);
    expect($result->reason->name)->toBe($outcome)
        ->and($result->retryAfterSeconds)->toBe(60)
        ->and($result->verdict)->toBe(VerificationVerdict::Undetermined)
        ->and(serialize($result))->not->toContain('OMITTED')
        ->and($http->requests)->toHaveCount(1);
})->with([
    [200, 'Data_validation_failed', 'ServiceError'],
    [500, 'Data_validation_failed', 'ServiceError'],
    [500, 'Request_limit_exceeded', 'Throttled'],
    [503, 'Request_limit_exceeded', 'Unavailable'],
]);

it('ignores a SOAP verdict on HTTP error and bounds the XML size', function ($response, string $outcome) {
    $http = new FakeHttp($response);
    $result = (new SwissUidClient($http->transport()))->verifyVat(new Vat('CHE123456788IVA'), institutional: true);
    expect($result->reason->name)->toBe($outcome)
        ->and($result->verdict)->toBe(VerificationVerdict::Undetermined)->and($http->requests)->toHaveCount(1);
})->with([
    [new Response(500, [], swissResponse('true', 'ValidateVatNumber')), 'Unavailable'],
    [new Response(404), 'Unavailable'],
    [new Response(429), 'Throttled'],
    [str_repeat('x', 65537), 'TooLarge'],
]);

it('rejects recovered namespace errors and keeps malformed data out of libxml diagnostics', function (bool $capture) {
    $previous = libxml_use_internal_errors($capture);
    libxml_clear_errors();
    try {
        $xml = str_replace('<s:Envelope ', '<s:Envelope undeclared:OMITTED="1" ', swissResponse('true'));
        $http = new FakeHttp($xml, '<OMITTED>');
        $registry = new SwissUidClient($http->transport());
        $number = new Uid('CHE123456788');

        expect($registry->verifyAssignment($number, true)->reason)->toBe(Outcome::Malformed)
            ->and($registry->verifyAssignment($number, true)->reason)->toBe(Outcome::Malformed)
            ->and(libxml_use_internal_errors())->toBe($capture)
            ->and(libxml_get_last_error())->toBeFalse()
            ->and(libxml_get_errors())->toBe([]);
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
})->with([true, false]);

it('preserves pending caller diagnostics and declines the SOAP request locally', function () {
    $previous = libxml_use_internal_errors(true);
    libxml_clear_errors();
    try {
        (new DOMDocument())->loadXML('<pending>');
        $errors = libxml_get_errors();
        $http = new FakeHttp(swissResponse('true'));
        $registry = new SwissUidClient($http->transport());

        expect($errors)->not->toBeEmpty()
            ->and($registry->verifyAssignment(new Uid('CHE123456788'), true)->reason->value)->toBe('configuration_error')
            ->and($http->requests)->toBe([])
            ->and(libxml_get_errors())->toEqual($errors);
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
});

// SOAP 1.1, section 4.2. A receiver may ignore an entry unless it is marked mustUnderstand.
it('ignores optional SOAP headers and refuses a mandatory one', function (string $header, Outcome $expected) {
    $xml = str_replace('<s:Body>', $header.'<s:Body>', swissResponse('false'));
    $result = (new SwissUidClient((new FakeHttp($xml))->transport()))->verifyAssignment(new Uid('CHE123456788'), institutional: true);
    expect($result->reason)->toBe($expected === Outcome::Found ? null : $expected)
        ->and($result->verdict)->toBe($expected === Outcome::Found ? VerificationVerdict::Negative : VerificationVerdict::Undetermined);
})->with([
    'empty' => ['<s:Header/>', Outcome::Found],
    'trace entry' => ['<s:Header><t:Activity xmlns:t="urn:trace">true</t:Activity></s:Header>', Outcome::Found],
    'optional entry in words' => ['<s:Header><t:Activity xmlns:t="urn:trace" s:mustUnderstand="false"/></s:Header>', Outcome::Found],
    'optional entry' => ['<s:Header><t:Activity xmlns:t="urn:trace" s:mustUnderstand="0"/></s:Header>', Outcome::Found],
    'mandatory entry' => ['<s:Header><t:Session xmlns:t="urn:trace" s:mustUnderstand="1"/></s:Header>', Outcome::Malformed],
    'mandatory entry in words' => ['<s:Header><t:Session xmlns:t="urn:trace" s:mustUnderstand="true"/></s:Header>', Outcome::Malformed],
    'two headers' => ['<s:Header/><s:Header/>', Outcome::Malformed],
    'header after the body' => ['</s:Body><s:Header/>', Outcome::Malformed],
]);

it('discards a reply when the HTTP client leaves its own libxml diagnostics behind', function (int $status) {
    $previous = libxml_use_internal_errors(true);
    libxml_clear_errors();
    try {
        $transport = new Transport(new class ($status) implements ClientInterface {
            public function __construct(private int $status)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                (new DOMDocument())->loadXML('<pending>');

                return new Response($this->status, [], swissResponse('true'));
            }
        }, new Psr17Factory(), new Psr17Factory());
        expect((new SwissUidClient($transport))->verifyAssignment(new Uid('CHE123456788'), true)->reason->value)->toBe('configuration_error')
            ->and(libxml_get_errors())->not->toBeEmpty();
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
})->with([200, 500]);

it('reports a Swiss UID transport failure without a provider response', function () {
    $http = new FakeHttp(new RuntimeException('PRIVATE'));
    $result = (new SwissUidClient($http->transport()))->verifyAssignment(new Uid('CHE123456788'), true);
    ServiceAssertions::assertTransportFailure($result, $http);
});

it('rejects a SOAP response encoded in EBCDIC before parsing', function () {
    // An IBM037 XML declaration and swissResponse('true'), encoded as IBM037.
    // libxml can recognize this encoding even when the declaration is unreadable as UTF-8.
    $xml = hex2bin(
        '4c6fa7949340a58599a28996957e7ff14bf07f4085958396848995877e7fc9c2d4f0f3f77f6f6e4ca27ac595'
        .'a5859396978540a7949395a27aa27e7f88a3a3977a6161a28388859481a24ba79493a29681974b96998761a2'
        .'968197618595a58593969785617f40a7949395a27aa47e7f88a3a3977a6161a6a6a64ba489844b8184948995'
        .'4b838861a7949395a261a4898460a6a2857f6e4ca27ac29684a86e4ca47ae58193898481a385e4c9c4d985a2'
        .'979695a2856e4ca47ae58193898481a385e4c9c4d985a2a493a36ea399a4854c61a47ae58193898481a385e4'
        .'c9c4d985a2a493a36e4c61a47ae58193898481a385e4c9c4d985a2979695a2856e4c61a27ac29684a86e4c61'
        .'a27ac595a585939697856e',
    );
    $http = new FakeHttp($xml);
    $answer = (new SwissUidClient($http->transport()))->verifyAssignment(new Uid('CHE123456788'), true);
    expect($answer->verdict)->toBe(VerificationVerdict::Undetermined)
        ->and($answer->reason)->toBe(Outcome::Malformed);
});

it('recognizes a Swiss quota fault up to the SOAP reply limit', function (int $bytes, Outcome $expected) {
    $fault = swissEnvelope(
        '<s:Fault><detail><u:businessFault xmlns:b="http://www.uid.admin.ch/xmlns/uid-wse-shared/2">'
        .'<b:error>Request_limit_exceeded</b:error></u:businessFault></detail></s:Fault>',
    );
    $http = new FakeHttp(new Response(500, [], str_pad($fault, $bytes)));
    $answer = (new SwissUidClient($http->transport()))->verifyAssignment(new Uid('CHE123456788'), true);
    expect($answer->verdict)->toBe(VerificationVerdict::Undetermined)
        ->and($answer->reason)->toBe($expected);
})->with([[65536, Outcome::Throttled], [65537, Outcome::Unavailable]]);

it('exposes separate assignment and VAT verifications', function () {
    expect(method_exists(SwissUidClient::class, 'verifyAssignment'))->toBeTrue()
        ->and(method_exists(SwissUidClient::class, 'verifyVat'))->toBeTrue();
});
