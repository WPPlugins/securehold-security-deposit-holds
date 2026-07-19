<?php

namespace SecureHoldWP\Vendor\Stripe\Exception\OAuth;

/**
 * Implements properties and methods common to all (non-SPL) Stripe OAuth
 * exceptions.
 */
abstract class OAuthErrorException extends \SecureHoldWP\Vendor\Stripe\Exception\ApiErrorException
{
    protected function constructErrorObject()
    {
        if (null === $this->jsonBody) {
            return null;
        }
        return \SecureHoldWP\Vendor\Stripe\OAuthErrorObject::constructFrom($this->jsonBody);
    }
}
