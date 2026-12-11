<?php
declare(strict_types=1);

/*
 * Commerce, Dual Catalog, Draft Carts, Orders & WhatsApp Flows (lib/Commerce.php)
 */

function cart_get(int $wsId, int $convId, int $contactId): array
{
    $c = row('SELECT * FROM carts WHERE conversation_id = ? AND workspace_id = ?', [$convId, $wsId]);
    if ($c) {
        $c['items'] = json_decode((string)$c['items_json'], true) ?: [];
        return $c;
    }
    q('INSERT INTO carts (workspace_id, conversation_id, contact_id, items_json, subtotal, status) VALUES (?,?,?,?,0,"active")',
        [$wsId, $convId, $contactId, '[]']);
    return ['id' => (int)db()->lastInsertId(), 'workspace_id' => $wsId, 'conversation_id' => $convId, 'contact_id' => $contactId, 'items' => [], 'subtotal' => 0.0, 'status' => 'active'];
}

/** Add or merge items [{sku, name, qty, price}] into the conversation's active cart. */
function cart_merge_items(int $wsId, int $convId, int $contactId, array $newItems, bool $replace = false): array
{
    $cart = cart_get($wsId, $convId, $contactId);
    $bySku = [];
    if (!$replace && ($cart['status'] ?? '') === 'active') {
        foreach ($cart['items'] as $it) $bySku[$it['sku']] = $it;
    }
    foreach ($newItems as $it) {
        $sku = (string)($it['sku'] ?? 'ITEM');
        $qty = max(1, (int)($it['qty'] ?? 1));
        $price = max(0.0, (float)($it['price'] ?? 0));
        $name = (string)($it['name'] ?? $sku);
        if (isset($bySku[$sku])) {
            $bySku[$sku]['qty'] += $qty;
            if ($price > 0) $bySku[$sku]['price'] = $price;
        } else {
            $bySku[$sku] = ['sku' => $sku, 'name' => $name, 'qty' => $qty, 'price' => $price];
        }
    }
    $items = array_values($bySku);
    $sub = 0.0;
    foreach ($items as $it) $sub += ((float)$it['price']) * ((int)$it['qty']);
    $sub = round($sub, 2);

    q("UPDATE carts SET items_json = ?, subtotal = ?, status = 'active', reminded_2h_at = NULL, reminded_24h_at = NULL, updated_at = NOW() WHERE id = ?",
        [json_encode($items, JSON_UNESCAPED_UNICODE), $sub, $cart['id']]);
    $cart['items'] = $items;
    $cart['subtotal'] = $sub;
    $cart['status'] = 'active';
    return $cart;
}

/** Compute subtotal, free-delivery nudge gap, shipping fee, and grand total for a workspace. */
function cart_pricing(array $ws, float $subtotal): array
{
    $thresh = max(0.0, (float)($ws['free_shipping_threshold'] ?? 999));
    $fee = max(0.0, (float)($ws['shipping_fee'] ?? 60));
    $belowBy = ($thresh > 0 && $subtotal > 0 && $subtotal < $thresh) ? round($thresh - $subtotal, 2) : 0.0;
    $ship = ($subtotal > 0 && $thresh > 0 && $subtotal < $thresh) ? $fee : 0.0;
    return [
        'subtotal' => round($subtotal, 2),
        'threshold' => $thresh,
        'below_by' => $belowBy,
        'shipping_fee' => $ship,
        'total' => round($subtotal + $ship, 2),
    ];
}

function cart_summary_lines(array $items, array $pricing): string
{
    $lines = [];
    foreach ($items as $it) {
        $lineTotal = round(((float)$it['price']) * ((int)$it['qty']), 2);
        $lines[] = "• {$it['name']} × {$it['qty']} — ₹" . number_format($lineTotal, 0);
    }
    $lines[] = 'Subtotal: ₹' . number_format($pricing['subtotal'], 0);
    $lines[] = $pricing['shipping_fee'] > 0
        ? ('Delivery: ₹' . number_format($pricing['shipping_fee'], 0) . ' (Free above ₹' . number_format($pricing['threshold'], 0) . ')')
        : 'Delivery: FREE';
    $lines[] = '*Total: ₹' . number_format($pricing['total'], 0) . '*';
    return implode("\n", $lines);
}

/** Build an interactive catalog payload (optionally filtered by category; uses Meta native catalog_message when no category filter is set). */
function build_catalog_interactive(int $wsId, array $acct, string $bodyText = '', string $category = ''): ?array
{
    $body = trim($bodyText) ?: 'Browse our products below and tap an item to add it to your basket:';
    $cat = trim($category);
    if (!empty($acct['catalog_id']) && $cat === '') {
        return [
            'interactive' => [
                'type' => 'catalog_message',
                'body' => ['text' => $body],
                'action' => ['name' => 'catalog_message'],
            ],
            'display_body' => "🛍️ Sent WhatsApp Catalog\n" . $body,
        ];
    }

    $usedCat = $cat;
    $prods = [];
    if ($cat !== '') {
        $prods = rows(
            "SELECT * FROM products WHERE workspace_id = ? AND in_stock = 1 AND LOWER(COALESCE(category, '')) LIKE LOWER(?) ORDER BY sort_order ASC, id ASC LIMIT 10",
            [$wsId, '%' . $cat . '%']
        );
    }
    if (!$prods) {
        if ($cat !== '' && !empty($acct['catalog_id'])) {
            return [
                'interactive' => [
                    'type' => 'catalog_message',
                    'body' => ['text' => $body],
                    'action' => ['name' => 'catalog_message'],
                ],
                'display_body' => "🛍️ Sent WhatsApp Catalog\n" . $body,
            ];
        }
        $usedCat = '';
        $prods = rows('SELECT * FROM products WHERE workspace_id = ? AND in_stock = 1 ORDER BY sort_order ASC, id ASC LIMIT 10', [$wsId]);
    }
    if (!$prods) return null;

    $rows = [];
    foreach ($prods as $p) {
        $desc = '₹' . number_format((float)$p['price'], 0) . ($p['unit'] ? ' · ' . $p['unit'] : '');
        if (!empty($p['description'])) $desc .= ' — ' . $p['description'];
        $rows[] = [
            'id' => 'addprod:' . $p['sku'],
            'title' => mb_substr($p['name'], 0, 24),
            'description' => mb_substr($desc, 0, 72),
        ];
    }
    $headerTitle = $usedCat !== '' ? mb_substr($usedCat, 0, 60) : 'Product Catalog';
    $sectionTitle = $usedCat !== '' ? mb_substr($usedCat, 0, 24) : 'Available Items';
    return [
        'interactive' => [
            'type' => 'list',
            'header' => ['type' => 'text', 'text' => $headerTitle],
            'body' => ['text' => $body],
            'action' => [
                'button' => 'View Products',
                'sections' => [['title' => $sectionTitle, 'rows' => $rows]],
            ],
        ],
        'display_body' => "🛍️ Product menu sent\n" . $body,
    ];
}

/** Pick the best in-stock add-on product to bridge the gap to free shipping (preferring items not yet in cart). */
function suggest_addon_product(int $wsId, float $belowBy, array $cartItems): ?array
{
    $prods = rows('SELECT * FROM products WHERE workspace_id = ? AND in_stock = 1 AND price > 0 ORDER BY price ASC, sort_order ASC, id ASC', [$wsId]);
    if (!$prods) return null;

    $inCart = [];
    foreach ($cartItems as $it) {
        if (!empty($it['sku'])) $inCart[(string)$it['sku']] = true;
    }
    $notInCart = array_values(array_filter($prods, fn($p) => empty($inCart[(string)$p['sku']])));

    foreach ($notInCart as $p) {
        if ((float)$p['price'] >= $belowBy) return $p;
    }
    if ($notInCart) {
        // Highest-priced item not in cart gets the basket closest to free delivery
        return $notInCart[count($notInCart) - 1];
    }
    foreach ($prods as $p) {
        if ((float)$p['price'] >= $belowBy) return $p;
    }
    return $prods[0];
}

/** Create an Order row from the active conversation cart + collected address fields. */
function create_order_from_cart(int $wsId, array $conv, array $contact, string $paymentMethod = 'razorpay'): ?array
{
    $ws = row('SELECT * FROM workspaces WHERE id = ?', [$wsId]) ?: [];
    $cart = cart_get($wsId, (int)$conv['id'], (int)$contact['id']);
    if ($cart['status'] !== 'active' || empty($cart['items'])) return null;

    $pricing = cart_pricing($ws, (float)$cart['subtotal']);
    $nextNum = (int)val('SELECT COUNT(*) FROM orders WHERE workspace_id = ?', [$wsId]) + 1001;
    $ordNum = 'ORD-' . $nextNum . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 3));

    // Attribute to most recent broadcast sent to this contact within last 7 days (if any)
    $bcId = val(
        "SELECT r.broadcast_id FROM broadcast_recipients r JOIN broadcasts b ON b.id = r.broadcast_id
         WHERE b.workspace_id = ? AND r.contact_id = ? AND r.status = 'sent'
           AND b.created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
         ORDER BY r.id DESC LIMIT 1",
        [$wsId, $contact['id']]
    );

    $cf = contact_custom($contact);
    $payStatus = $paymentMethod === 'cod' ? 'cod_pending' : 'pending';
    $ordStatus = $paymentMethod === 'cod' ? 'confirmed' : 'new';

    $ownsTransaction = !db()->inTransaction();
    if ($ownsTransaction) db()->beginTransaction();
    try {
        $claimed = q("UPDATE carts SET status = 'checked_out', updated_at = NOW()
            WHERE id = ? AND workspace_id = ? AND status = 'active' AND subtotal = ? AND items_json = ?",
            [$cart['id'], $wsId, $cart['subtotal'], $cart['items_json']]);
        if ($claimed->rowCount() !== 1) {
            if ($ownsTransaction) db()->rollBack();
            return null;
        }

        q('INSERT INTO orders (workspace_id, order_number, contact_id, conversation_id, broadcast_id, items_json,
             subtotal, shipping_fee, total, currency, customer_name, shipping_address, pincode, landmark,
             payment_method, payment_status, order_status, ad_source_id, ctwa_clid)
           VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)', [
            $wsId, $ordNum, $contact['id'], $conv['id'], $bcId ?: null,
            json_encode($cart['items'], JSON_UNESCAPED_UNICODE),
            $pricing['subtotal'], $pricing['shipping_fee'], $pricing['total'], $ws['currency'] ?? 'INR',
            $contact['name'] ?: 'Customer',
            $contact['address'] ?: ($cf['address'] ?? ''),
            $contact['pincode'] ?: ($cf['pincode'] ?? ''),
            $cf['landmark'] ?? null,
            $paymentMethod, $payStatus, $ordStatus,
            $conv['ad_source_id'] ?? null, $conv['ctwa_clid'] ?? null,
        ]);
        $oid = (int)db()->lastInsertId();

        q('UPDATE contacts SET last_order_at = NOW(), customer_type = IF(customer_type = "unknown", "b2c", customer_type) WHERE id = ?', [$contact['id']]);

        $order = row('SELECT * FROM orders WHERE id = ?', [$oid]);
        if ($ownsTransaction) db()->commit();
    } catch (Throwable $e) {
        if ($ownsTransaction && db()->inTransaction()) db()->rollBack();
        throw $e;
    }
    if ($paymentMethod === 'cod' && $order) {
        finalize_confirmed_order($wsId, $order, $contact);
    }
    return $order;
}

/** Sync confirmed/paid order to Google Sheets, tag contact as customer, fire Meta CAPI Purchase & automations. */
function finalize_confirmed_order(int $wsId, array $order, array $contact): void
{
    modify_contact_tag((int)$contact['id'], 'customer', true);

    if (empty($order['sheets_synced_at'])) {
        $items = json_decode((string)$order['items_json'], true) ?: [];
        $itemStr = implode('; ', array_map(fn($i) => "{$i['name']} x{$i['qty']}", $items));
        $sync = sheets_sync_row($wsId, 'orders', [
            'date' => $order['created_at'],
            'order_number' => $order['order_number'],
            'name' => $order['customer_name'] ?: $contact['name'],
            'phone' => '+' . $contact['wa_id'],
            'items' => $itemStr,
            'subtotal' => $order['subtotal'],
            'shipping_fee' => $order['shipping_fee'],
            'total' => $order['total'],
            'payment_method' => strtoupper((string)$order['payment_method']),
            'payment_status' => $order['payment_status'],
            'address' => trim(($order['shipping_address'] ?? '') . ' ' . ($order['pincode'] ?? '') . ' ' . ($order['landmark'] ?? '')),
            'ad_source_id' => $order['ad_source_id'] ?? '',
            'campaign' => $contact['ad_campaign_name'] ?? '',
        ]);
        if ($sync['ok']) q('UPDATE orders SET sheets_synced_at = NOW() WHERE id = ?', [$order['id']]);
    }

    if (empty($order['capi_sent_at'])) {
        if (meta_capi_event($wsId, 'Purchase', $contact, $order['ctwa_clid'] ?: null, (float)$order['total'])) {
            q('UPDATE orders SET capi_sent_at = NOW() WHERE id = ?', [$order['id']]);
        }
    }

    if (!empty($order['conversation_id'])) {
        q("UPDATE conversations SET lead_stage = 'won', lead_value = COALESCE(lead_value, 0) + ? WHERE id = ?", [(float)$order['total'], $order['conversation_id']]);
    }
}

/** Ready-to-use static WhatsApp Flow JSON v6.0 templates (no encrypted data endpoint needed). */
function preset_wa_flow_json(string $kind): array
{
    if ($kind === 'b2b_qualifier') {
        return [
            'name' => 'B2B Wholesale Qualifier',
            'cta' => 'Share Requirements',
            'body' => 'Tell us about your business in 30 seconds to receive our wholesale rate card and sample kit options.',
            'field_map' => [
                'business_name' => 'custom.business_name',
                'business_type' => 'custom.business_type',
                'city' => 'city',
                'products_needed' => 'custom.products_needed',
                'monthly_volume' => 'custom.monthly_volume',
            ],
            'json' => [
                'version' => '6.0',
                'screens' => [[
                    'id' => 'QUALIFIER',
                    'title' => 'Wholesale Enquiry',
                    'terminal' => true,
                    'layout' => [
                        'type' => 'SingleColumnLayout',
                        'children' => [
                            ['type' => 'TextInput', 'name' => 'business_name', 'label' => 'Business / Shop Name', 'required' => true],
                            [
                                'type' => 'Dropdown', 'name' => 'business_type', 'label' => 'Business Type', 'required' => true,
                                'data-source' => [
                                    ['id' => 'kirana', 'title' => 'Kirana / Retail Shop'],
                                    ['id' => 'restaurant', 'title' => 'Restaurant / Hotel'],
                                    ['id' => 'caterer', 'title' => 'Catering Service'],
                                    ['id' => 'distributor', 'title' => 'Distributor / Wholesaler'],
                                    ['id' => 'other', 'title' => 'Other Business'],
                                ],
                            ],
                            ['type' => 'TextInput', 'name' => 'city', 'label' => 'City / Area', 'required' => true],
                            ['type' => 'TextInput', 'name' => 'products_needed', 'label' => 'Products & Pack Sizes Needed', 'required' => true],
                            ['type' => 'TextInput', 'name' => 'monthly_volume', 'label' => 'Expected Monthly Volume (kg / ₹)', 'required' => true],
                            [
                                'type' => 'Footer', 'label' => 'Get Rate Card',
                                'on-click-action' => [
                                    'name' => 'complete',
                                    'payload' => [
                                        'flow_kind' => 'b2b_qualifier',
                                        'business_name' => '${form.business_name}',
                                        'business_type' => '${form.business_type}',
                                        'city' => '${form.city}',
                                        'products_needed' => '${form.products_needed}',
                                        'monthly_volume' => '${form.monthly_volume}',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ]],
            ],
        ];
    }

    // Default: Delivery Address Flow
    return [
        'name' => 'Delivery Address Form',
        'cta' => 'Enter Address',
        'body' => 'Tap below to enter your delivery address and pincode so we can confirm your order.',
        'field_map' => [
            'customer_name' => 'name',
            'address' => 'address',
            'pincode' => 'pincode',
            'landmark' => 'custom.landmark',
        ],
        'json' => [
            'version' => '6.0',
            'screens' => [[
                'id' => 'ADDRESS',
                'title' => 'Delivery Details',
                'terminal' => true,
                'layout' => [
                    'type' => 'SingleColumnLayout',
                    'children' => [
                        ['type' => 'TextInput', 'name' => 'customer_name', 'label' => 'Full Name', 'required' => true],
                        ['type' => 'TextArea', 'name' => 'address', 'label' => 'House / Flat, Street & Area', 'required' => true],
                        ['type' => 'TextInput', 'name' => 'pincode', 'label' => 'Pincode (6 digits)', 'input-type' => 'number', 'required' => true],
                        ['type' => 'TextInput', 'name' => 'landmark', 'label' => 'Nearby Landmark (Optional)', 'required' => false],
                        [
                            'type' => 'Footer', 'label' => 'Save Address',
                            'on-click-action' => [
                                'name' => 'complete',
                                'payload' => [
                                    'flow_kind' => 'address',
                                    'customer_name' => '${form.customer_name}',
                                    'address' => '${form.address}',
                                    'pincode' => '${form.pincode}',
                                    'landmark' => '${form.landmark}',
                                ],
                            ],
                        ],
                    ],
                ],
            ]],
        ],
    ];
}

/** Apply incoming nfm_reply WhatsApp Flow JSON answers to the contact record. */
function apply_flow_answers_to_contact(int $wsId, int $contactId, array $answers): void
{
    $flowId = !empty($answers['flow_token']) && preg_match('/^wf_(\d+)_/', (string)$answers['flow_token'], $m) ? (int)$m[1] : 0;
    $map = [];
    if ($flowId) {
        $wf = row('SELECT kind, field_map_json FROM wa_flows WHERE id = ? AND workspace_id = ?', [$flowId, $wsId]);
        if ($wf) {
            $map = json_decode((string)$wf['field_map_json'], true) ?: [];
            if ($wf['kind'] === 'b2b_qualifier') q("UPDATE contacts SET customer_type = 'b2b' WHERE id = ?", [$contactId]);
        }
    }
    if (($answers['flow_kind'] ?? '') === 'b2b_qualifier') {
        q("UPDATE contacts SET customer_type = 'b2b' WHERE id = ?", [$contactId]);
    }
    $updates = [];
    foreach ($answers as $k => $v) {
        if (in_array($k, ['flow_token', 'flow_kind'], true) || !is_scalar($v)) continue;
        $target = $map[$k] ?? $k;
        if (str_starts_with($target, 'custom.')) {
            $updates[substr($target, 7)] = (string)$v;
        } elseif ($target === 'customer_name') {
            $updates['name'] = (string)$v;
        } else {
            $updates[$target] = (string)$v;
        }
    }
    if ($updates) set_contact_custom($contactId, $updates);
}
