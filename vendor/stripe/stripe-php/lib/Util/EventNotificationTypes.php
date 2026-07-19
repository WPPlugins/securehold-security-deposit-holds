<?php

namespace SecureHoldWP\Vendor\Stripe\Util;

class EventNotificationTypes
{
    const v2EventMapping = [
        // The beginning of the section generated from our OpenAPI spec
        \SecureHoldWP\Vendor\Stripe\Events\V1BillingMeterErrorReportTriggeredEventNotification::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V1BillingMeterErrorReportTriggeredEventNotification::class,
        \SecureHoldWP\Vendor\Stripe\Events\V1BillingMeterNoMeterFoundEventNotification::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V1BillingMeterNoMeterFoundEventNotification::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CommerceProductCatalogImportsFailedEventNotification::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CommerceProductCatalogImportsFailedEventNotification::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CommerceProductCatalogImportsProcessingEventNotification::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CommerceProductCatalogImportsProcessingEventNotification::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CommerceProductCatalogImportsSucceededEventNotification::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CommerceProductCatalogImportsSucceededEventNotification::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CommerceProductCatalogImportsSucceededWithErrorsEventNotification::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CommerceProductCatalogImportsSucceededWithErrorsEventNotification::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountClosedEventNotification::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountClosedEventNotification::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountCreatedEventNotification::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountCreatedEventNotification::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountUpdatedEventNotification::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountUpdatedEventNotification::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingConfigurationCustomerCapabilityStatusUpdatedEventNotification::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingConfigurationCustomerCapabilityStatusUpdatedEventNotification::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingConfigurationCustomerUpdatedEventNotification::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingConfigurationCustomerUpdatedEventNotification::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingConfigurationMerchantCapabilityStatusUpdatedEventNotification::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingConfigurationMerchantCapabilityStatusUpdatedEventNotification::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingConfigurationMerchantUpdatedEventNotification::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingConfigurationMerchantUpdatedEventNotification::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingConfigurationRecipientCapabilityStatusUpdatedEventNotification::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingConfigurationRecipientCapabilityStatusUpdatedEventNotification::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingConfigurationRecipientUpdatedEventNotification::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingConfigurationRecipientUpdatedEventNotification::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingDefaultsUpdatedEventNotification::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingDefaultsUpdatedEventNotification::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingFutureRequirementsUpdatedEventNotification::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingFutureRequirementsUpdatedEventNotification::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingIdentityUpdatedEventNotification::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingIdentityUpdatedEventNotification::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingRequirementsUpdatedEventNotification::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountIncludingRequirementsUpdatedEventNotification::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountLinkReturnedEventNotification::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountLinkReturnedEventNotification::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountPersonCreatedEventNotification::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountPersonCreatedEventNotification::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountPersonDeletedEventNotification::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountPersonDeletedEventNotification::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountPersonUpdatedEventNotification::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CoreAccountPersonUpdatedEventNotification::class,
        \SecureHoldWP\Vendor\Stripe\Events\V2CoreEventDestinationPingEventNotification::LOOKUP_TYPE => \SecureHoldWP\Vendor\Stripe\Events\V2CoreEventDestinationPingEventNotification::class,
    ];
}
