<?php

namespace App\Enums;

enum CertificateStatus: string
{
    /** 域名尚未指向此服务器；每小时重试一次。 */
    case WaitingDns = 'waiting_dns';
    case Issuing = 'issuing';
    case Active = 'active';
    case Failed = 'failed';
}
