<?php

declare(strict_types=1);
session_start();

require __DIR__ . '/db.php';

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

$message = $_SESSION['message'] ?? '';
unset($_SESSION['message']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        exit('Invalid request token. Reload the page and try again.');
    }

    try {
        $items = json_decode((string)($_POST['cart'] ?? '[]'), true);
        $payment = (string)($_POST['payment_method'] ?? 'cash');

        if (!is_array($items) || $items === []) {
            throw new RuntimeException('Your cart is empty.');
        }

        if (!in_array($payment, ['cash', 'card', 'other'], true)) {
            throw new RuntimeException('Choose a valid payment method.');
        }

        $quantities = [];
        foreach ($items as $item) {
            $id = filter_var($item['product_id'] ?? null, FILTER_VALIDATE_INT);
            $quantity = filter_var($item['quantity'] ?? null, FILTER_VALIDATE_INT);

            if (!$id || !$quantity || $quantity < 1) {
                throw new RuntimeException('A cart item is invalid.');
            }

            $quantities[$id] = ($quantities[$id] ?? 0) + $quantity;
        }
        ksort($quantities);

        $pdo->beginTransaction();

        $findProduct = $pdo->prepare(
            'SELECT id, sku, name, price, stock_quantity
             FROM products
             WHERE id = :id AND active = TRUE
             FOR UPDATE'
        );

        $cartProducts = [];
        foreach ($quantities as $id => $quantity) {
            $findProduct->execute(['id' => $id]);
            $product = $findProduct->fetch();

            if (!$product) {
                throw new RuntimeException('A product in the cart could not be found.');
            }

            if ((int)$product['stock_quantity'] < $quantity) {
                throw new RuntimeException('Not enough stock for ' . $product['name'] . '.');
            }

            $cartProducts[$id] = $product;
        }

        $subtotalCents = 0;
        foreach ($quantities as $id => $quantity) {
            $unitPriceCents = (int)round((float)$cartProducts[$id]['price'] * 100);
            $subtotalCents += $unitPriceCents * $quantity;
        }

        $taxCents = 0; // Add your tax calculation here.
        $totalCents = $subtotalCents + $taxCents;
        $receipt = 'R-' . bin2hex(random_bytes(8));

        $stmt = $pdo->prepare(
            'INSERT INTO sales
                (receipt_number, subtotal, tax, total, payment_method)
             VALUES (:receipt, :subtotal, :tax, :total, :payment)
             RETURNING id'
        );
        $stmt->execute([
            'receipt' => $receipt,
            'subtotal' => number_format($subtotalCents / 100, 2, '.', ''),
            'tax' => number_format($taxCents / 100, 2, '.', ''),
            'total' => number_format($totalCents / 100, 2, '.', ''),
            'payment' => $payment,
        ]);
        $saleId = (int)$stmt->fetchColumn();

        $insertItem = $pdo->prepare(
            'INSERT INTO sale_items
                (sale_id, product_id, product_name, quantity, unit_price, line_total)
             VALUES
                (:sale_id, :product_id, :name, :quantity, :price, :line_total)'
        );

        $updateStock = $pdo->prepare(
            'UPDATE products
             SET stock_quantity = stock_quantity - :quantity,
                 updated_at = NOW()
             WHERE id = :id'
        );

        $insertMovement = $pdo->prepare(
            "INSERT INTO stock_movements
                (product_id, quantity_change, reason, sale_id)
             VALUES (:id, :change, 'sale', :sale_id)"
        );

        foreach ($quantities as $id => $quantity) {
            $product = $cartProducts[$id];
            $unitPriceCents = (int)round((float)$product['price'] * 100);

            $insertItem->execute([
                'sale_id' => $saleId,
                'product_id' => $id,
                'name' => $product['name'],
                'quantity' => $quantity,
                'price' => number_format($unitPriceCents / 100, 2, '.', ''),
                'line_total' => number_format(($unitPriceCents * $quantity) / 100, 2, '.', ''),
            ]);

            $updateStock->execute([
                'quantity' => $quantity,
                'id' => $id,
            ]);

            $insertMovement->execute([
                'id' => $id,
                'change' => -$quantity,
                'sale_id' => $saleId,
            ]);
        }

        $pdo->commit();

        $_SESSION['message'] = 'Sale completed. Receipt: ' . $receipt;
        header('Location: pos.php');
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $message = $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Something went wrong while completing the sale.';
        if (!$e instanceof RuntimeException) {
            error_log((string)$e);
        }
    }
}

$products = $pdo->query(
    'SELECT id, sku, name, price, stock_quantity
     FROM products
     WHERE active = TRUE AND stock_quantity > 0
     ORDER BY name'
)->fetchAll();

$recentSales = $pdo->query(
    'SELECT receipt_number, total, payment_method, created_at
     FROM sales
     ORDER BY created_at DESC
     LIMIT 10'
)->fetchAll();
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Point of Sale | Store Manager</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <link href="style.css" rel="stylesheet">
</head>

<body>
    <div class="app-shell">
        <nav class="app-nav" aria-label="Main navigation">
            <a class="brand" href="inventory.php">
                <span class="brand-mark"><i class="bi bi-grid-1x2-fill"></i></span>
                <span>Store Manager</span>
            </a>
            <div class="nav-links">
                <a href="inventory.php"><i class="bi bi-box-seam"></i><span>Inventory</span></a>
                <a class="active" href="pos.php"><i class="bi bi-credit-card-2-front"></i><span>Point of sale</span></a>
            </div>
        </nav>

        <main class="page-main">
            <div class="page-heading">
                <div>
                    <h1>Point of Sale</h1>
                    <p>Build an order and complete the checkout.</p>
                </div>
                <div class="status-chip">Register ready</div>
            </div>

            <?php if ($message !== ''): ?>
                <div class="alert alert-info alert-dismissible fade show" role="alert">
                    <i class="bi bi-info-circle me-2"></i><?= h($message) ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            <?php endif; ?>

            <div class="pos-layout">
                <section class="panel">
                    <div class="panel-header">
                        <h2>Available products</h2>
                        <span class="badge badge-success"><?= count($products) ?> in stock</span>
                    </div>
                    <div class="pos-product-grid">
                        <?php foreach ($products as $product): ?>
                            <article class="product-card">
                                <div>
                                    <div class="product-card-top">
                                        <h3><?= h($product['name']) ?></h3>
                                        <span class="badge badge-success"><?= (int)$product['stock_quantity'] ?> left</span>
                                    </div>
                                    <div class="product-sku"><?= h($product['sku']) ?></div>
                                    <div class="product-price">$<?= h(number_format((float)$product['price'], 2)) ?></div>
                                </div>
                                <div class="product-actions">
                                    <input type="number" min="1" max="<?= (int)$product['stock_quantity'] ?>" value="1"
                                        class="form-control" id="qty-<?= (int)$product['id'] ?>" aria-label="Quantity">
                                    <button type="button" class="btn btn-outline-primary"
                                        onclick='addToCart(<?= (int)$product['id'] ?>,
                                            <?= json_encode($product['name'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>,
                                            <?= (float)$product['price'] ?>,
                                            <?= (int)$product['stock_quantity'] ?>)'>
                                        <i class="bi bi-plus-lg me-1"></i>Add
                                    </button>
                                </div>
                            </article>
                        <?php endforeach; ?>
                        <?php if (!$products): ?>
                            <div class="cart-empty" style="grid-column: 1/-1;">
                                <div><i class="bi bi-box-seam"></i>No products are currently in stock.</div>
                            </div>
                        <?php endif; ?>
                    </div>
                </section>

                <aside class="panel cart-panel">
                    <div class="panel-header">
                        <h2>Current sale</h2>
                        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="clearCart()">Clear</button>
                    </div>
                    <div class="panel-body">
                        <form method="post" id="sale-form">
                            <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
                            <input type="hidden" name="cart" id="cart-data" value="[]">

                            <div id="cart-list" class="cart-list">
                                <div class="cart-empty"><div><i class="bi bi-bag"></i>Your cart is empty</div></div>
                            </div>

                            <div class="cart-summary">
                                <div class="summary-row"><span>Subtotal</span><strong id="subtotal">$0.00</strong></div>
                                <div class="summary-row"><span>Tax</span><strong>$0.00</strong></div>
                                <div class="summary-total"><span>Total</span><strong id="total">$0.00</strong></div>
                            </div>

                            <label class="form-label">Payment method</label>
                            <div class="payment-grid">
                                <div class="payment-option">
                                    <input type="radio" name="payment_method" value="cash" id="pay-cash" checked>
                                    <label for="pay-cash"><i class="bi bi-cash-stack"></i>Cash</label>
                                </div>
                                <div class="payment-option">
                                    <input type="radio" name="payment_method" value="card" id="pay-card">
                                    <label for="pay-card"><i class="bi bi-credit-card"></i>Card</label>
                                </div>
                                <div class="payment-option">
                                    <input type="radio" name="payment_method" value="other" id="pay-other">
                                    <label for="pay-other"><i class="bi bi-three-dots"></i>Other</label>
                                </div>
                            </div>

                            <button type="submit" class="btn btn-primary w-100">
                                <i class="bi bi-check2-circle me-1"></i>Complete sale
                            </button>
                        </form>
                    </div>
                </aside>
            </div>

            <section class="panel mt-3">
                <div class="panel-header"><h2>Recent sales</h2></div>
                <div class="table-responsive">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Receipt</th>
                                <th class="text-end">Total</th>
                                <th>Payment</th>
                                <th>Date</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($recentSales as $sale): ?>
                                <tr>
                                    <td class="fw-bold"><?= h($sale['receipt_number']) ?></td>
                                    <td class="text-end fw-semibold">$<?= h(number_format((float)$sale['total'], 2)) ?></td>
                                    <td><span class="badge badge-success"><?= h(ucfirst($sale['payment_method'])) ?></span></td>
                                    <td class="text-secondary"><?= h($sale['created_at']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (!$recentSales): ?>
                                <tr><td colspan="4" class="text-center text-secondary py-5">No sales recorded yet.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        </main>
    </div>

    <script>
        const cart = new Map();

        function addToCart(id, name, price, stock) {
            const input = document.getElementById('qty-' + id);
            const quantity = Number.parseInt(input.value, 10);

            if (!Number.isInteger(quantity) || quantity < 1) {
                alert('Enter a quantity of at least 1.');
                return;
            }

            const existing = cart.get(id);
            const nextQuantity = quantity + (existing ? existing.quantity : 0);

            if (nextQuantity > stock) {
                alert('Only ' + stock + ' units are available.');
                return;
            }

            cart.set(id, {
                product_id: id,
                quantity: nextQuantity,
                name: name,
                price: Number(price),
                stock: stock
            });

            renderCart();
        }

        function changeQuantity(id, delta) {
            const item = cart.get(id);
            if (!item) return;

            const nextQuantity = item.quantity + delta;
            if (nextQuantity < 1) {
                cart.delete(id);
            } else if (nextQuantity <= item.stock) {
                item.quantity = nextQuantity;
                cart.set(id, item);
            }
            renderCart();
        }

        function renderCart() {
            const list = document.getElementById('cart-list');
            list.replaceChildren();
            let subtotal = 0;

            if (cart.size === 0) {
                list.innerHTML = '<div class="cart-empty"><div><i class="bi bi-bag"></i>Your cart is empty</div></div>';
            } else {
                for (const item of cart.values()) {
                    subtotal += item.price * item.quantity;
                    const row = document.createElement('div');
                    row.className = 'cart-row';
                    row.innerHTML =
                        '<div><div class="cart-row-name"></div><div class="cart-row-meta"></div></div>' +
                        '<div class="cart-qty">' +
                            '<button type="button" class="qty-button" aria-label="Decrease quantity">−</button>' +
                            '<strong>' + item.quantity + '</strong>' +
                            '<button type="button" class="qty-button" aria-label="Increase quantity">+</button>' +
                        '</div>';
                    row.querySelector('.cart-row-name').textContent = item.name;
                    row.querySelector('.cart-row-meta').textContent =
                        '$' + item.price.toFixed(2) + ' × ' + item.quantity;
                    row.querySelectorAll('.qty-button')[0].addEventListener('click', () => changeQuantity(item.product_id, -1));
                    row.querySelectorAll('.qty-button')[1].addEventListener('click', () => changeQuantity(item.product_id, 1));
                    list.appendChild(row);
                }
            }

            const formatted = '$' + subtotal.toFixed(2);
            document.getElementById('subtotal').textContent = formatted;
            document.getElementById('total').textContent = formatted;

            document.getElementById('cart-data').value = JSON.stringify(
                Array.from(cart.values()).map(({
                    product_id,
                    quantity
                }) => ({
                    product_id,
                    quantity
                }))
            );
        }

        function clearCart() {
            cart.clear();
            renderCart();
        }

        document.getElementById('sale-form').addEventListener('submit', function(event) {
            if (cart.size === 0) {
                event.preventDefault();
                alert('Add at least one product to the cart.');
            }
        });
    </script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>

</html>