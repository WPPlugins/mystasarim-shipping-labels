<?php

namespace WCYurtici\Vendor\Picqer\Barcode\Types;

use WCYurtici\Vendor\Picqer\Barcode\Barcode;

interface TypeInterface
{
    public function getBarcode(string $code): Barcode;
}
