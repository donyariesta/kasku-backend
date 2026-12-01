<?php

namespace App\Support;

final class Constants
{
    public const SETTING_PAYMENT_COLLECTION_STARTDATE = 3;
    public const SETTING_TENANT_TYPE = 1;
    public const SETTING_GOOGLE_TAG_ID = 6;
    public const SETTING_FINANCIAL_PERIOD = 7;

    public const FINANCIAL_PERIOD_NONE = 'none';
    public const FINANCIAL_PERIOD_MONTHLY = 'monthly';
    public const FINANCIAL_PERIOD_YEARLY = 'yearly';
    public const FINANCIAL_PERIODS = [
        self::FINANCIAL_PERIOD_NONE,
        self::FINANCIAL_PERIOD_MONTHLY,
        self::FINANCIAL_PERIOD_YEARLY,
    ];

    public const TENANT_TYPE_EVENT = 'event';
    public const TENANT_TYPE_NEIGHBORHOOD = 'neighborhood';
    public const TENANT_TYPE_SCHOOL = 'school';

    public const STATUS_ACTIVE = 'active';
}
