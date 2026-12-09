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
        $action = (string)($_POST['action'] ?? '');

        if ($action === 'add') {
            $sku = trim((string)($_POST['sku'] ?? ''));
            $name = trim((string)($_POST['name'] ?? ''));
            $price = $_POST['price'] ?? '';
            $stock = filter_var($_POST['stock'] ?? null, FILTER_VALIDATE_INT);

            if (
                $sku === '' ||
                $name === '' ||
                !is_numeric($price) ||
                (float)$price < 0 ||
                $stock === false ||
                $stock < 0
            ) {
                throw new RuntimeException('Enter valid product details.');
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare(
                'INSERT INTO products (sku, name, price, stock_quantity)
                 VALUES (:sku, :name, :price, :stock)
                 RETURNING id'
            );
            $stmt->execute([
                'sku' => $sku,
                'name' => $name,
                'price' => number_format((float)$price, 2, '.', ''),
                'stock' => $stock,
            ]);
            $productId = (int)$stmt->fetchColumn();

            if ($stock > 0) {
                $stmt = $pdo->prepare(
                    "INSERT INTO stock_movements
                        (product_id, quantity_change, reason, note)
                     VALUES (:id, :quantity, 'restock', 'Opening stock')"
                );
                $stmt->execute([
                    'id' => $productId,
                    'quantity' => $stock,
                ]);
            }

            $pdo->commit();
            $_SESSION['message'] = 'Product added successfully.';
        } elseif ($action === 'restock') {
            $productId = filter_var($_POST['product_id'] ?? null, FILTER_VALIDATE_INT);
            $quantity = filter_var($_POST['quantity'] ?? null, FILTER_VALIDATE_INT);

            if (!$productId || !$quantity || $quantity < 1) {
                throw new RuntimeException('Choose a product and enter a valid quantity.');
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare(
                'UPDATE products
                 SET stock_quantity = stock_quantity + :quantity,
                     updated_at = NOW()
                 WHERE id = :id AND active = TRUE'
            );
            $stmt->execute([
                'quantity' => $quantity,
                'id' => $productId,
            ]);

            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException('Product not found or inactive.');
            }

            $stmt = $pdo->prepare(
                "INSERT INTO stock_movements (product_id, quantity_change, reason)
                 VALUES (:id, :quantity, 'restock')"
            );
            $stmt->execute([
                'id' => $productId,
                'quantity' => $quantity,
            ]);

            $pdo->commit();
            $_SESSION['message'] = 'Stock restocked successfully.';
        }

        header('Location: inventory.php');
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        if ($e instanceof RuntimeException) {
            $message = $e->getMessage();
        } elseif ($e instanceof PDOException && $e->getCode() === '23505') {
            $message = 'That SKU is already in use.';
        } else {
            error_log((string)$e);
            $message = 'Something went wrong while saving.';
        }
    }
}

$products = $pdo->query(
    'SELECT id, sku, name, price, stock_quantity
     FROM products
     WHERE active = TRUE
     ORDER BY name'
)->fetchAll();


?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Inventory | Store Manager</title>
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
                <a class="active" href="inventory.php"><i class="bi bi-box-seam"></i><span>Inventory</span></a>
                <a href="pos.php"><i class="bi bi-credit-card-2-front"></i><span>Point of sale</span></a>
            </div>
        </nav>

        <main class="page-main">
            <div class="page-heading">
                <div>
                    <h1>Inventory</h1>
                    <p>Manage products, pricing, and stock availability.</p>
                </div>
                <div class="status-chip">Live inventory</div>
            </div>

            <?php if ($message !== ''): ?>
                <div class="alert alert-info alert-dismissible fade show" role="alert">
                    <i class="bi bi-info-circle me-2"></i><?= h($message) ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            <?php endif; ?>

            <div class="inventory-layout">
                <aside class="inventory-tools">
                    <section class="panel">
                        <div class="panel-header"><h2><i class="bi bi-plus-circle me-2 text-primary"></i>Add product</h2></div>
                        <div class="panel-body">
                            <form method="post" class="row g-3">
                                <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
                                <input type="hidden" name="action" value="add">
                                <div class="col-12">
                                    <label for="sku" class="form-label">SKU</label>
                                    <input id="sku" name="sku" class="form-control" maxlength="64" placeholder="e.g. SKU-1001" required>
                                </div>
                                <div class="col-12">
                                    <label for="name" class="form-label">Product name</label>
                                    <input id="name" name="name" class="form-control" maxlength="200" placeholder="Enter product name" required>
                                </div>
                                <div class="col-6">
                                    <label for="price" class="form-label">Price</label>
                                    <input id="price" name="price" type="number" min="0" step="0.01" class="form-control" placeholder="0.00" required>
                                </div>
                                <div class="col-6">
                                    <label for="stock" class="form-label">Opening stock</label>
                                    <input id="stock" name="stock" type="number" min="0" step="1" value="0" class="form-control" required>
                                </div>
                                <div class="col-12">
                                    <button class="btn btn-primary w-100" type="submit">
                                        <i class="bi bi-plus-lg me-1"></i>Add product
                                    </button>
                                </div>
                            </form>
                        </div>
                    </section>

                    <section class="panel">
                        <div class="panel-header"><h2><i class="bi bi-arrow-down-up me-2 text-primary"></i>Restock</h2></div>
                        <div class="panel-body">
                            <form method="post" class="row g-3">
                                <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
                                <input type="hidden" name="action" value="restock">
                                <div class="col-12">
                                    <label for="product_id" class="form-label">Product</label>
                                    <select id="product_id" name="product_id" class="form-select" required>
                                        <?php foreach ($products as $product): ?>
                                            <option value="<?= (int)$product['id'] ?>">
                                                <?= h($product['sku'] . ' — ' . $product['name']) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-12">
                                    <label for="quantity" class="form-label">Quantity to add</label>
                                    <input id="quantity" name="quantity" type="number" min="1" step="1" class="form-control" placeholder="Enter quantity" required>
                                </div>
                                <div class="col-12">
                                    <button class="btn btn-outline-primary w-100" type="submit">
                                        <i class="bi bi-box-arrow-in-down me-1"></i>Restock product
                                    </button>
                                </div>
                            </form>
                        </div>
                    </section>
                </aside>

                <section class="panel">
                    <div class="panel-header">
                        <h2>Product catalog</h2>
                        <div class="search-wrap">
                            <i class="bi bi-search"></i>
                            <input type="search" id="inventorySearch" class="form-control" placeholder="Search catalog..." autocomplete="off">
                        </div>
                    </div>
                    <div class="table-responsive">
                        <table class="table" id="inventoryTable">
                            <thead>
                                <tr>
                                    <th>SKU</th>
                                    <th>Product</th>
                                    <th class="text-end">Price</th>
                                    <th class="text-end">Stock</th>
                                    <th class="text-end">Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($products as $product): ?>
                                    <?php $stock = (int)$product['stock_quantity']; ?>
                                    <tr class="product-row">
                                        <td class="text-secondary"><?= h($product['sku']) ?></td>
                                        <td class="fw-bold"><?= h($product['name']) ?></td>
                                        <td class="text-end fw-semibold">$<?= h(number_format((float)$product['price'], 2)) ?></td>
                                        <td class="text-end"><?= $stock ?></td>
                                        <td class="text-end">
                                            <span class="badge <?= $stock > 0 ? 'badge-success' : 'badge-warning' ?>">
                                                <?= $stock > 0 ? 'In stock' : 'Low stock' ?>
                                            </span>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                <?php if (!$products): ?>
                                    <tr><td colspan="5" class="text-center text-secondary py-5">No products in the catalog yet.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </section>
            </div>
        </main>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        const inventorySearch = document.getElementById('inventorySearch');
        const inventoryRows = document.querySelectorAll('#inventoryTable .product-row');

        inventorySearch.addEventListener('input', function() {
            const searchTerm = this.value.trim().toLowerCase();
            inventoryRows.forEach(function(row) {
                row.style.display = row.textContent.toLowerCase().includes(searchTerm) ? '' : 'none';
            });
        });
    </script>
</body>
</html>