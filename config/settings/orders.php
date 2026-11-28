<?php

declare(strict_types=1);

/*
 * Settings of orders, the cart and add-ons (Admin → Settings → General →
 * Orders, cart & add-ons).
 * Same format as config/settings.php.
 */
return [
    'orders.cart_max_items' => ['group' => 'orders', 'type' => 'int', 'default' => 20, 'label' => 'Maximum items in a cart', 'rules' => 'required|int|min:1|max:50'],
    'orders.cart_retention_days' => ['group' => 'orders', 'type' => 'int', 'default' => 30, 'label' => 'Delete carts not changed for … days', 'help' => 'Carts of customers who do not order are removed after this time. Prices are never stored in a cart.', 'rules' => 'required|int|min:1|max:365'],
    'orders.first_period_discount_cap_months' => ['group' => 'orders', 'type' => 'int', 'default' => 0, 'label' => 'Cap first-period discounts at … months', 'help' => 'First-period-only discounts (first-period sales and bundles, coupons for the first payment only) are a percentage of the first billing period, so they grow with the cycle: 50 % off the first period is 50 % of a whole year when the customer pays annually. With a value above 0 these discounts together take at most this many months of the cycle\'s price per month off an item (e.g. 1 = one month\'s worth, whatever the cycle). 0 = no cap. Permanent discounts, customer-group discounts, coupons on every renewal and a domain\'s own first-year price are not capped.', 'rules' => 'required|int|min:0|max:36'],
];
