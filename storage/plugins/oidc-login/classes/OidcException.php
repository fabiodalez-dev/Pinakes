<?php
declare(strict_types=1);

namespace App\Plugins\OidcLogin;

/**
 * A refused sign-in. $reason is one of the codes the login page translates
 * (OidcLoginPlugin::errorMessage()); the exception message is the detail for
 * the log and is never shown to the visitor.
 */
final class OidcException extends \RuntimeException
{
    /** The state is unknown, already used, expired, or from another browser. */
    public const STATE = 'state';
    /** The provider did not answer, or its answer cannot be used. */
    public const PROVIDER = 'provider';
    /** The person (or the provider) cancelled the sign-in. */
    public const DENIED = 'denied';
    /** The ID token failed a check. */
    public const TOKEN = 'token';
    /** The provider does not vouch for the e-mail address. */
    public const EMAIL_UNVERIFIED = 'email_unverified';
    /** No Pinakes account is linked to this identity. */
    public const NOT_LINKED = 'not_linked';
    /** An account exists, but only its owner may link it. */
    public const LINK_REQUIRED = 'link_required';
    /** The identity already belongs to another Pinakes account. */
    public const IDENTITY_TAKEN = 'identity_taken';
    /** This account is already linked to another identity of the provider. */
    public const OTHER_IDENTITY = 'other_identity';
    /** The plugin is not configured. */
    public const UNAVAILABLE = 'unavailable';

    public function __construct(public readonly string $reason, string $detail = '', ?\Throwable $previous = null)
    {
        parent::__construct($detail !== '' ? $detail : $reason, 0, $previous);
    }
}
