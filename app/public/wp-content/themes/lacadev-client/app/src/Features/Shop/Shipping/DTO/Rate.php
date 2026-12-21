<?php

/**
 * DTO cước phí vận chuyển trả về từ hãng.
 *
 * @package LacaDevClientChild
 */

namespace App\Features\Shop\Shipping\DTO;

if (!defined('ABSPATH')) {
    exit;
}

final class Rate
{
    public string $carrier;
    public string $service_code;
    public string $label;
    public int $cost;
    public string $eta_text;

    public function __construct(
        string $carrier,
        string $service_code,
        string $label,
        int $cost,
        string $eta_text = ''
    ) {
        $this->carrier = $carrier;
        $this->service_code = $service_code;
        $this->label = $label;
        $this->cost = max(0, $cost);
        $this->eta_text = $eta_text;
    }
}
