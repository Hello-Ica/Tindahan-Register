<?php
session_start();
date_default_timezone_set('Asia/Manila');

$db = new PDO('sqlite:' . __DIR__ . '/store.db');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
// Money is stored in centavos to avoid rounding errors
$db->exec('CREATE TABLE IF NOT EXISTS products (id INTEGER PRIMARY KEY, name TEXT, price INTEGER, stock INTEGER)');
$db->exec('CREATE TABLE IF NOT EXISTS sales (id INTEGER PRIMARY KEY, items TEXT, total INTEGER, cash INTEGER, created TEXT)');
$db->exec('CREATE TABLE IF NOT EXISTS utang (id INTEGER PRIMARY KEY, customer TEXT, note TEXT, amount INTEGER, created TEXT)');

$categories = ['Food', 'Drinks', 'Hygiene', 'Household', 'Others'];
// Add the category column to an existing store.db without losing products
if (!in_array('category', array_column($db->query('PRAGMA table_info(products)')->fetchAll(PDO::FETCH_ASSOC), 'name'))) {
    $db->exec("ALTER TABLE products ADD COLUMN category TEXT DEFAULT 'Others'");
}

$_SESSION['cart'] ??= [];
$_SESSION['token'] ??= bin2hex(random_bytes(16));

function e($s) { return htmlspecialchars((string)$s, ENT_QUOTES); }
function peso($c) { return '₱' . number_format($c / 100, 2); }
function find($db, $id) {
    $q = $db->prepare('SELECT * FROM products WHERE id = ?');
    $q->execute([$id]);
    return $q->fetch(PDO::FETCH_ASSOC);
}

// Return items like "2 x COKE, 1 x CHIPS" to stock, matching by product name
function restock($db, $items) {
    foreach (explode(', ', $items) as $item) {
        if (preg_match('/^(\d+) x (.+)$/', $item, $m)) {
            $db->prepare('UPDATE products SET stock = stock + ? WHERE id = (SELECT id FROM products WHERE name = ? COLLATE NOCASE LIMIT 1)')->execute([(int)$m[1], $m[2]]);
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['token'], $_POST['token'] ?? '')) exit('Please reload the page.');
    $msg = '';

    if (isset($_POST['add'])) {
        $p = find($db, (int)$_POST['add']);
        $qty = $_SESSION['cart'][$p['id'] ?? 0] ?? 0;
        if ($p && $qty < $p['stock']) $_SESSION['cart'][$p['id']] = $qty + 1;
        else $msg = 'Not enough stock.';
    } elseif (isset($_POST['minus'])) {
        $id = (int)$_POST['minus'];
        if (isset($_SESSION['cart'][$id]) && --$_SESSION['cart'][$id] < 1) unset($_SESSION['cart'][$id]);
    } elseif (isset($_POST['remove'])) {
        unset($_SESSION['cart'][(int)$_POST['remove']]);
    } elseif (isset($_POST['save'])) {
        $id = (int)$_POST['save'];
        $name = mb_strtoupper(trim($_POST['name'] ?? ''), 'UTF-8');
        $price = (int)round((float)$_POST['price'] * 100);
        $stock = (int)$_POST['stock'];
        $category = in_array($_POST['category'] ?? '', $categories) ? $_POST['category'] : 'Others';
        if ($name !== '' && $price > 0 && $stock >= 0) {
            $db->prepare('UPDATE products SET name = ?, price = ?, stock = ?, category = ? WHERE id = ?')->execute([$name, $price, $stock, $category, $id]);
            $msg = 'Saved.';
        } else $msg = 'Check the product details.';
    } elseif (isset($_POST['delete'])) {
        $id = (int)$_POST['delete'];
        $db->prepare('DELETE FROM products WHERE id = ?')->execute([$id]);
        unset($_SESSION['cart'][$id]);
        $msg = 'Product deleted.';
    } elseif (isset($_POST['void'])) {
        $db->beginTransaction();
        $q = $db->prepare('SELECT items FROM sales WHERE id = ?');
        $q->execute([(int)$_POST['void']]);
        $items = $q->fetchColumn();
        if ($items !== false) {
            restock($db, $items);
            $db->prepare('DELETE FROM sales WHERE id = ?')->execute([(int)$_POST['void']]);
            $msg = 'Sale voided.';
        }
        $db->commit();
    } elseif (isset($_POST['new'])) {
        $name = mb_strtoupper(trim($_POST['name'] ?? ''), 'UTF-8');
        $price = (int)round((float)$_POST['price'] * 100);
        $stock = (int)$_POST['stock'];
        $category = in_array($_POST['category'] ?? '', $categories) ? $_POST['category'] : 'Others';
        if ($name !== '' && $price > 0 && $stock >= 0) {
            $db->prepare('INSERT INTO products (name, price, stock, category) VALUES (?, ?, ?, ?)')->execute([$name, $price, $stock, $category]);
        } else $msg = 'Check the product details.';
    } elseif (isset($_POST['credit'])) {
        $customer = mb_strtoupper(trim($_POST['customer'] ?? ''), 'UTF-8');
        $total = 0;
        $items = [];
        if ($customer === '') {
            $msg = 'Enter the customer name.';
        } else {
            $db->beginTransaction();
            foreach ($_SESSION['cart'] as $id => $qty) {
                $p = find($db, $id);
                if (!$p || $p['stock'] < $qty) { $msg = 'Not enough stock.'; break; }
                $total += $p['price'] * $qty;
                $items[] = "$qty x {$p['name']}";
                $db->prepare('UPDATE products SET stock = stock - ? WHERE id = ?')->execute([$qty, $id]);
            }
            if (!$msg && !$items) $msg = 'Cart is empty.';
            if ($msg) {
                $db->rollBack();
            } else {
                $db->prepare('INSERT INTO utang (customer, note, amount, created) VALUES (?, ?, ?, ?)')
                   ->execute([$customer, implode(', ', $items), $total, date('Y-m-d H:i:s')]);
                $db->commit();
                $_SESSION['cart'] = [];
                $msg = peso($total) . ' put on utang for ' . $customer . '.';
            }
        }
    } elseif (isset($_POST['collect'])) {
        $customer = $_POST['customer'] ?? '';
        $amount = (int)round((float)$_POST['amount'] * 100);
        $q = $db->prepare('SELECT COALESCE(SUM(amount), 0) FROM utang WHERE customer = ?');
        $q->execute([$customer]);
        $balance = $q->fetchColumn();
        if ($amount > 0 && $amount <= $balance) {
            $db->prepare('INSERT INTO utang (customer, note, amount, created) VALUES (?, ?, ?, ?)')
               ->execute([$customer, 'PAYMENT', -$amount, date('Y-m-d H:i:s')]);
            $msg = 'Received ' . peso($amount) . '. Balance: ' . peso($balance - $amount);
        } else $msg = 'Payment must be more than 0 and not more than the balance.';
    } elseif (isset($_POST['voidu'])) {
        $db->beginTransaction();
        $q = $db->prepare('SELECT * FROM utang WHERE id = ?');
        $q->execute([(int)$_POST['voidu']]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            if ($row['amount'] > 0) restock($db, $row['note']);
            $db->prepare('DELETE FROM utang WHERE id = ?')->execute([$row['id']]);
            $msg = 'Entry removed.';
        }
        $db->commit();
    } elseif (isset($_POST['pay'])) {
        $cash = (int)round((float)$_POST['cash'] * 100);
        $total = 0;
        $items = [];
        $db->beginTransaction();
        foreach ($_SESSION['cart'] as $id => $qty) {
            $p = find($db, $id);
            if (!$p || $p['stock'] < $qty) { $msg = 'Not enough stock.'; break; }
            $total += $p['price'] * $qty;
            $items[] = "$qty x {$p['name']}";
            $db->prepare('UPDATE products SET stock = stock - ? WHERE id = ?')->execute([$qty, $id]);
        }
        if (!$msg && !$items) $msg = 'Cart is empty.';
        if (!$msg && $cash < $total) $msg = 'Cash is not enough.';
        if ($msg) {
            $db->rollBack();
        } else {
            $db->prepare('INSERT INTO sales (items, total, cash, created) VALUES (?, ?, ?, ?)')
               ->execute([implode(', ', $items), $total, $cash, date('Y-m-d H:i:s')]);
            $db->commit();
            $_SESSION['cart'] = [];
            $msg = 'Paid. Change: ' . peso($cash - $total);
        }
    }
    $_SESSION['msg'] = $msg;
    header('Location: ' . $_SERVER['REQUEST_URI']); // avoids double submit on refresh
    exit;
}

$msg = $_SESSION['msg'] ?? '';
unset($_SESSION['msg']);
$products = $db->query('SELECT * FROM products ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
$q = $db->prepare('SELECT COALESCE(SUM(total), 0) FROM sales WHERE created LIKE ?');
$q->execute([date('Y-m-d') . '%']);
$today = $q->fetchColumn();
$token = '<input type="hidden" name="token" value="' . e($_SESSION['token']) . '">';
$total = 0;
$admin = ($_GET['tab'] ?? '') === 'admin';
$utang = ($_GET['tab'] ?? '') === 'utang';
$c = trim($_GET['c'] ?? '');
$sales = ($_GET['tab'] ?? '') === 'sales';
$date = $_GET['date'] ?? date('Y-m-d');
if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) $date = date('Y-m-d');
$q = $db->prepare('SELECT COALESCE(-SUM(amount), 0) FROM utang WHERE amount < 0 AND created LIKE ?');
$q->execute([date('Y-m-d') . '%']);
$collected = $q->fetchColumn();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Sari-Sari Store Register</title>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Fragment+Mono&family=Poppins:wght@700&display=swap">
<link rel="stylesheet" href="style.css">
</head>
<body>
<h1>Tindahan register</h1>
<p>Sales today: <strong><?= peso($today) ?></strong><br>Utang collected today: <strong><?= peso($collected) ?></strong></p>
<?php if ($msg): ?><p class="msg"><?= e($msg) ?></p><?php endif; ?>
<nav>
  <a href="index.php" <?= $admin || $utang || $sales ? '' : 'class="active"' ?>>Register</a>
  <a href="index.php?tab=sales" <?= $sales ? 'class="active"' : '' ?>>Sales</a>
  <a href="index.php?tab=utang" <?= $utang ? 'class="active"' : '' ?>>Utang</a>
  <a href="index.php?tab=admin" <?= $admin ? 'class="active"' : '' ?>>Admin</a>
</nav>
<?php if ($utang): ?>
<?php if ($c !== ''):
    $q = $db->prepare('SELECT COALESCE(SUM(amount), 0) FROM utang WHERE customer = ?');
    $q->execute([$c]);
    $balance = $q->fetchColumn();
    $q = $db->prepare('SELECT * FROM utang WHERE customer = ? ORDER BY id DESC');
    $q->execute([$c]); ?>
<p><a href="index.php?tab=utang">← All customers</a></p>
<h2><?= e($c) ?></h2>
<p class="total">Owes: <?= peso($balance) ?></p>
<form method="post">
  <?= $token ?>
  <input type="hidden" name="customer" value="<?= e($c) ?>">
  <input name="amount" type="number" step="0.01" min="0.01" value="<?= number_format(max($balance, 0) / 100, 2, '.', '') ?>" required>
  <button name="collect">Receive payment</button>
</form>
<h3>History</h3>
<table>
  <tr><th>Date</th><th>Details</th><th>Amount</th><th></th></tr>
  <?php foreach ($q as $row): ?>
  <tr>
    <td><?= date('Y-m-d g:i:s A', strtotime($row['created'])) ?></td>
    <td><?= e($row['note']) ?></td>
    <td><?= $row['amount'] < 0 ? '−' : '' ?><?= peso(abs($row['amount'])) ?></td>
    <td>
      <form method="post">
        <?= $token ?>
        <button name="voidu" value="<?= $row['id'] ?>" onclick="return confirm('Remove this entry? Items on it go back to stock.')">Void</button>
      </form>
    </td>
  </tr>
  <?php endforeach; ?>
</table>
<?php else:
    $owing = $db->query('SELECT customer, SUM(amount) AS balance FROM utang GROUP BY customer HAVING balance <> 0 ORDER BY customer')->fetchAll(PDO::FETCH_ASSOC); ?>
<h2>Utang</h2>
<p class="total">Total owed: <?= peso(array_sum(array_column($owing, 'balance'))) ?></p>
<table>
  <tr><th>Customer</th><th>Balance</th></tr>
  <?php foreach ($owing as $row): ?>
  <tr>
    <td><a href="index.php?tab=utang&c=<?= urlencode($row['customer']) ?>"><?= e($row['customer']) ?></a></td>
    <td><?= peso($row['balance']) ?></td>
  </tr>
  <?php endforeach; ?>
</table>
<?php if (!$owing): ?><p>Nobody owes anything right now.</p><?php endif; ?>
<?php endif; ?>
<?php elseif ($sales):
    $q = $db->prepare('SELECT * FROM sales WHERE created LIKE ? ORDER BY id DESC');
    $q->execute([$date . '%']);
    $day = $q->fetchAll(PDO::FETCH_ASSOC);
    $prev = date('Y-m-d', strtotime($date . ' -1 day'));
    $next = date('Y-m-d', strtotime($date . ' +1 day')); ?>
<h2>Sales</h2>
<form method="get">
  <input type="hidden" name="tab" value="sales">
  <a href="index.php?tab=sales&date=<?= $prev ?>">← Previous</a>
  <input type="date" name="date" value="<?= $date ?>" max="<?= date('Y-m-d') ?>" onchange="this.form.submit()">
  <?php if ($date < date('Y-m-d')): ?><a href="index.php?tab=sales&date=<?= $next ?>">Next →</a><?php endif; ?>
</form>
<p class="total"><?= date('F j, Y', strtotime($date)) ?>: <?= peso(array_sum(array_column($day, 'total'))) ?></p>
<table>
  <tr><th>Time</th><th>Items</th><th>Total</th><th></th></tr>
  <?php foreach ($day as $sale): ?>
  <tr>
    <td><?= date('g:i:s A', strtotime($sale['created'])) ?></td>
    <td><?= e($sale['items']) ?></td>
    <td><?= peso($sale['total']) ?></td>
    <td>
      <form method="post">
        <?= $token ?>
        <button name="void" value="<?= $sale['id'] ?>" onclick="return confirm('Void this sale?')">Void</button>
      </form>
    </td>
  </tr>
  <?php endforeach; ?>
</table>
<?php if (!$day): ?><p>No sales on this day.</p><?php endif; ?>

<h3>Daily totals</h3>
<table>
  <tr><th>Date</th><th>Sales</th><th>Total</th></tr>
  <?php foreach ($db->query('SELECT substr(created, 1, 10) AS day, COUNT(*) AS n, SUM(total) AS t FROM sales GROUP BY day ORDER BY day DESC LIMIT 31') as $row): ?>
  <tr>
    <td><a href="index.php?tab=sales&date=<?= $row['day'] ?>"><?= date('M j, Y', strtotime($row['day'])) ?></a></td>
    <td><?= $row['n'] ?></td>
    <td><?= peso($row['t']) ?></td>
  </tr>
  <?php endforeach; ?>
</table>
<?php elseif (!$admin): ?>
<main>
  <section>
    <h2>Products</h2>
    <form method="post">
      <?= $token ?>
      <?php foreach ($categories as $category):
          $group = array_filter($products, fn($p) => $p['category'] === $category);
          if (!$group) continue; ?>
        <h3><?= e($category) ?></h3>
        <div class="items">
        <?php foreach ($group as $p): ?>
          <button name="add" value="<?= $p['id'] ?>" <?= $p['stock'] < 1 ? 'disabled' : '' ?>>
            <?= e($p['name']) ?><br><?= peso($p['price']) ?>
          </button>
        <?php endforeach; ?>
        </div>
      <?php endforeach; ?>
    </form>

  </section>

  <section>
    <h2>Cart</h2>
    <form method="post">
      <?= $token ?>
      <table>
      <?php foreach ($_SESSION['cart'] as $id => $qty):
          $p = find($db, $id);
          if (!$p) continue;
          $total += $p['price'] * $qty; ?>
        <tr>
          <td><?= e($p['name']) ?></td>
          <td>
            <button name="minus" value="<?= $id ?>" aria-label="Less">−</button>
            <?= $qty ?>
            <button name="add" value="<?= $id ?>" aria-label="More">+</button>
          </td>
          <td><?= peso($p['price'] * $qty) ?></td>
          <td><button name="remove" value="<?= $id ?>">Remove</button></td>
        </tr>
      <?php endforeach; ?>
      </table>
    </form>
    <p class="total">Total: <?= peso($total) ?></p>
    <form method="post">
      <?= $token ?>
      <input name="cash" type="number" step="0.01" min="0" placeholder="Cash received" required>
      <button name="pay">Pay</button>
    </form>
    <h3>Utang</h3>
    <form method="post">
      <?= $token ?>
      <input name="customer" list="customers" placeholder="Customer name" required>
      <datalist id="customers">
        <?php foreach ($db->query('SELECT DISTINCT customer FROM utang ORDER BY customer') as $row): ?>
          <option value="<?= e($row['customer']) ?>">
        <?php endforeach; ?>
      </datalist>
      <button name="credit">Put on utang</button>
    </form>
  </section>
</main>
<?php else: ?>
<h3>Add a product</h3>
<form method="post">
  <?= $token ?>
  <input name="name" placeholder="Name" required>
  <input name="price" type="number" step="0.01" min="0.01" placeholder="Price" required>
  <input name="stock" type="number" min="0" placeholder="Stock" required>
  <select name="category">
    <?php foreach ($categories as $category): ?>
      <option><?= e($category) ?></option>
    <?php endforeach; ?>
  </select>
  <button name="new">Add product</button>
</form>
<h2>Products</h2>
<div class="scroll">
<table>
  <tr><th>Name</th><th>Category</th><th>Price (₱)</th><th>Stock</th><th></th></tr>
  <?php foreach ($products as $p): $f = 'p' . $p['id']; ?>
  <tr>
    <td><input form="<?= $f ?>" name="name" value="<?= e($p['name']) ?>" required></td>
    <td><select form="<?= $f ?>" name="category">
      <?php foreach ($categories as $category): ?>
        <option <?= $category === $p['category'] ? 'selected' : '' ?>><?= e($category) ?></option>
      <?php endforeach; ?>
    </select></td>
    <td><input form="<?= $f ?>" name="price" type="number" step="0.01" min="0.01" value="<?= number_format($p['price'] / 100, 2, '.', '') ?>" required></td>
    <td><input form="<?= $f ?>" name="stock" type="number" min="0" value="<?= $p['stock'] ?>" required></td>
    <td>
      <form method="post" id="<?= $f ?>">
        <?= $token ?>
        <button name="save" value="<?= $p['id'] ?>">Save</button>
        <button name="delete" value="<?= $p['id'] ?>" formnovalidate onclick="return confirm('Delete this product?')">Delete</button>
      </form>
    </td>
  </tr>
  <?php endforeach; ?>
</table>
</div>

<?php endif; ?>
</body>
</html>
