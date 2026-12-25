<?php

declare(strict_types=1);

/*
 * SPDX-License-Identifier: MIT
 */

namespace Stdnum\Online;

/** What one explicit operation established. The text values are stable for storage and JSON. */
enum Outcome: string
{
    /**
     * The service returned a matching record, a page of results or a batch. A page can be empty and
     * each entry of a batch has its own outcome. Only this outcome carries a value.
     */
    case Found = 'found';
    /** The provider answered without settling the question. */
    case Unknown = 'unknown';
    /** The provider explicitly reported no match for this query. */
    case NotFound = 'not_found';
    /** The register withdrew the entry and asks holders of copies to delete them. */
    case Removed = 'removed';
    /** The input or subject falls outside the operation's scope. */
    case OutOfScope = 'out_of_scope';
    /** A local prerequisite for preparing the request or reading its reply is missing. */
    case ConfigurationError = 'configuration_error';
    /** The reply broke the documented format or named another identifier. */
    case Malformed = 'malformed';
    /** Several rows matched or contradicted each other. */
    case Ambiguous = 'ambiguous';
    /** The service rejected the request or reported an error of its own. */
    case ServiceError = 'service_error';
    /** The provider denied access. Stop and check the access rules. */
    case AccessDenied = 'access_denied';
    /** The service is limiting requests. Honor retryAfterSeconds when supplied. */
    case Throttled = 'throttled';
    /** The service was down or its reply could not be read. */
    case Unavailable = 'unavailable';
    /** VIES reported a timeout. */
    case Timeout = 'timeout';
    /** The HTTP client failed. No usable response was available. */
    case TransportError = 'transport_error';
    /** The provider closed the service for good. No client in this release returns it. */
    case Discontinued = 'discontinued';
    /** The service answered with a redirect, which the library did not follow. */
    case Redirect = 'redirect';
    /** The reply exceeded a size limit of the client. */
    case TooLarge = 'too_large';
    /** Your ANAF gate is busy or still in its pause. No request was sent. */
    case LocalThrottle = 'local_throttle';
    /** The ANAF gate cannot trust its stored state. An operator must recover it. */
    case GateFailure = 'gate_failure';
}
