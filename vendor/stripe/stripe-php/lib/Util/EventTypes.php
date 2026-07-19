<?php

namespace SecureHoldWP\Vendor\Stripe\Util;

class EventTypes
{
    const v2EventMapping = [
        // The beginning of the section generated from our OpenAPI spec
        \SecureHoldWP\Vendor\Stripe\Events\V1BillingMeterErrorReportTriggeredEvent::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V1BillingMeterErrorReportTriggeredEvent::class,
        \SecureHoldWP\Vendor\Stripe\Events\V1BillingMeterNoMeterFoundEvent::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V1BillingMeterNoMeterFoundEvent::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CommerceProductCatalogImportsFailedEvent::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CommerceProductCatalogImportsFailedEvent::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CommerceProductCatalogImportsProcessingEvent::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CommerceProductCatalogImportsProcessingEvent::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CommerceProductCatalogImportsSucceededEvent::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CommerceProductCatalogImportsSucceededEvent::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CommerceProductCatalogImportsSucceededWithErrorsEvent::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CommerceProductCatalogImportsSucceededWithErrorsEvent::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountClosedEvent::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountClosedEvent::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountCreatedEvent::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountCreatedEvent::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountUpdatedEvent::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountUpdatedEvent::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingConfigurationCustomerCapabilityStatusUpdatedEvent::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingConfigurationCustomerCapabilityStatusUpdatedEvent::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingConfigurationCustomerUpdatedEvent::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingConfigurationCustomerUpdatedEvent::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingConfigurationMerchantCapabilityStatusUpdatedEvent::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingConfigurationMerchantCapabilityStatusUpdatedEvent::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingConfigurationMerchantUpdatedEvent::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingConfigurationMerchantUpdatedEvent::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingConfigurationRecipientCapabilityStatusUpdatedEvent::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingConfigurationRecipientCapabilityStatusUpdatedEvent::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingConfigurationRecipientUpdatedEvent::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingConfigurationRecipientUpdatedEvent::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingDefaultsUpdatedEvent::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingDefaultsUpdatedEvent::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingFutureRequirementsUpdatedEvent::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingFutureRequirementsUpdatedEvent::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingIdentityUpdatedEvent::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingIdentityUpdatedEvent::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingRequirementsUpdatedEvent::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingRequirementsUpdatedEvent::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountLinkReturnedEvent::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountLinkReturnedEvent::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountPersonCreatedEvent::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountPersonCreatedEvent::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountPersonDeletedEvent::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountPersonDeletedEvent::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountPersonUpdatedEvent::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountPersonUpdatedEvent::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CoreEventDestinationPingEvent::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CoreEventDestinationPingEvent::class,
    ];
}
