<?php
require_once __DIR__ . '/../lib/bootstrap.php';

$action = post('action');
if (!shop_books_visible() && in_array($action, ['add', 'set', 'checkout'], true)) {
    $_SESSION['cart'] = [];
    if ($action !== 'checkout') {
        json_out(['ok' => false, 'error' => 'hidden', 'count' => cart_count()]);
    }
}
if ($action === 'add') {
    $id = (int) post('book_id');
    $qty = max(1, (int) post('qty') ?: 1);
    $st = db()->prepare('SELECT id FROM books WHERE id = ?');
    $st->execute([$id]);
    if ($st->fetch()) {
        cart_set($id, (cart()[$id] ?? 0) + $qty);
    }
} elseif ($action === 'add_program') {
    $id = (int) post('program_id');
    $st = db()->prepare('SELECT id FROM programs WHERE id = ?');
    $st->execute([$id]);
    if ($st->fetch()) {
        cart_program_set($id, 1);
    }
} elseif ($action === 'set') {
    cart_set((int) post('book_id'), (int) post('qty'));
} elseif ($action === 'set_program') {
    cart_program_set((int) post('program_id'), (int) post('qty'));
} elseif ($action === 'clear') {
    $_SESSION['cart'] = [];
    $_SESSION['cart_programs'] = [];
} elseif ($action === 'checkout') {
    $u = current_user();
    if (!$u) {
        json_out(['ok' => false, 'error' => 'login'], 401);
    }
    if (!can_buy_shop($u)) {
        json_out(['ok' => false, 'error' => 'shop_account'], 403);
    }
    $items = cart();
    $progItems = cart_programs();
    if (!$items && !$progItems) {
        json_out(['ok' => false, 'error' => 'empty']);
    }
    $books = [];
    if ($items) {
        $ids = array_map('intval', array_keys($items));
        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = db()->prepare("SELECT * FROM books WHERE id IN ($in)");
        $st->execute($ids);
        foreach ($st as $b) {
            $books[$b['id']] = $b;
        }
    }
    $progs = [];
    if ($progItems) {
        $pids = array_map('intval', array_keys($progItems));
        $pin = implode(',', array_fill(0, count($pids), '?'));
        $pst = db()->prepare("SELECT * FROM programs WHERE id IN ($pin)");
        $pst->execute($pids);
        foreach ($pst as $p) {
            $progs[$p['id']] = $p;
        }
    }
    $basket = [];
    $lines = [];
    $sub = 0;
    foreach ($items as $id => $qty) {
        if (!isset($books[$id])) {
            continue;
        }
        $b = $books[$id];
        $qty = max(1, (int) $qty);
        if (!$b['is_digital'] && (int) $b['stock'] < $qty) {
            json_out(['ok' => false, 'error' => 'stock']);
        }
        $sub += (int) $b['price'] * $qty;
        $b['qty'] = $qty;
        $lines[] = $b;
        $basket[] = [
            'name' => $b['title'],
            'price' => (int) $b['price'],
            'qty' => $qty,
            'book_id' => (int) $b['id'],
            'is_digital' => (int) $b['is_digital'],
        ];
    }
    foreach ($progItems as $id => $qty) {
        if (!isset($progs[$id])) {
            continue;
        }
        $p = $progs[$id];
        $price = (int) ($p['price_now'] ?? 0);
        $sub += $price;
        $line = $p;
        $line['qty'] = 1;
        $line['price'] = $price;
        $line['is_digital'] = 1;
        $lines[] = $line;
        $basket[] = [
            'name' => $p['title'],
            'price' => $price,
            'qty' => 1,
            'program_id' => (int) $p['id'],
            'is_digital' => 1,
        ];
    }
    if (!$basket) {
        json_out(['ok' => false, 'error' => 'empty']);
    }
    $hasDigitalLine = false;
    foreach ($basket as $line) {
        if (!empty($line['is_digital'])) {
            $hasDigitalLine = true;
            break;
        }
    }
    if (function_exists('legal_sales_accepted') && !legal_sales_accepted($hasDigitalLine ?: null)) {
        json_out(['ok' => false, 'error' => 'consent', 'message' => legal_sales_error()], 422);
    }
    $coupon = strtoupper(post('coupon'));
    $hasPhysical = false;
    foreach ($basket as $line) {
        if (empty($line['is_digital'])) {
            $hasPhysical = true;
            break;
        }
    }
    $mode = $hasPhysical ? 'kargo' : 'dijital';
    $ship = shipping_fee_for_lines($lines, (int) $sub); // sepet.php ile aynı hesap
    $applied = campaign_resolve_for_cart($lines, $sub, $ship, $coupon);
    $sub = max(0, $sub - (int) $applied['discount']);
    $ship = (int) $applied['ship'];
    if ($mode === 'dijital') {
        $ship = 0;
    }
    $coupon = (string) ($applied['code'] ?? $coupon);
    $total = $sub + $ship;
    if ($ship > 0) {
        $basket[] = ['name' => 'Kargo', 'price' => $ship, 'qty' => 1];
    }
    $snap = [];
    $addrId = 0;
    if ($hasPhysical) {
        $addr = checkout_resolve_address($u);
        if (($addr['error'] ?? '') !== '' || empty($addr['snap'])) {
            json_out(['ok' => false, 'error' => 'address', 'message' => (string) ($addr['message'] ?? '')], 422);
        }
        $snap = $addr['snap'];
        $addrId = (int) ($snap['id'] ?? 0);
    }
    $payment = payment_create((int) $u['id'], 'kitap', $total, $basket, [
        'ship_mode' => $mode,
        'coupon' => $coupon ?: null,
        'address_id' => $addrId,
        'address' => $snap ?: null,
    ]);
    $_SESSION['cart'] = [];
    $_SESSION['cart_programs'] = [];
    json_out(['ok' => true, 'pay_url' => payment_checkout_url($payment), 'count' => 0]);
} elseif ($action === 'checkout_program') {
    $u = current_user();
    if (!$u) {
        json_out(['ok' => false, 'error' => 'login'], 401);
    }
    if (!can_buy_shop($u)) {
        json_out(['ok' => false, 'error' => 'shop_account'], 403);
    }
    $id = (int) post('program_id');
    $st = db()->prepare('SELECT * FROM programs WHERE id = ?');
    $st->execute([$id]);
    $p = $st->fetch();
    if (!$p) {
        json_out(['ok' => false, 'error' => 'empty']);
    }
    if (function_exists('legal_sales_accepted') && !legal_sales_accepted(true)) {
        json_out(['ok' => false, 'error' => 'consent', 'message' => legal_sales_error()], 422);
    }
    $price = (int) ($p['price_now'] ?? 0);
    $basket = [[
        'name' => (string) $p['title'],
        'price' => $price,
        'qty' => 1,
        'program_id' => (int) $p['id'],
        'is_digital' => 1,
    ]];
    $payment = payment_create((int) $u['id'], 'kitap', max(0, $price), $basket, [
        'ship_mode' => 'dijital',
        'program_id' => (int) $p['id'],
    ]);
    json_out(['ok' => true, 'pay_url' => payment_checkout_url($payment), 'count' => cart_count()]);
}

json_out(['ok' => true, 'count' => cart_count()]);
