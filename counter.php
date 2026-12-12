<?php
// 1990s-style visitor counter for ozzyhelix.xyz.
// Stores the count in data/counter.txt and renders it as an odometer-style SVG image.
//
// Usage:
//   <img src="counter.php" alt="visitors">          render odometer (increments count)
//   counter.php?view=1                              render odometer without incrementing
//   counter.php?raw=1                               plain zero-padded number, no increment
//   counter.php?reset=1                             reset count to 0
//   counter.php?set=1234                            set count to a value

$dataDir = __DIR__ . '/data';
$counterFile = $dataDir . '/counter.txt';
$digits = 7;

function read_count($file) {
    if (!is_file($file)) return 0;
    $raw = @file_get_contents($file);
    if ($raw === false || $raw === '') return 0;
    return max(0, (int) trim($raw));
}

function write_count($file, $dir, $n) {
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    // Write atomically-ish with lock.
    $ok = @file_put_contents($file, (string) max(0, (int) $n), LOCK_EX);
    if ($ok === false) {
        // Fallback: try fopen
        $fp = @fopen($file, 'c+');
        if ($fp) {
            if (flock($fp, LOCK_EX)) {
                ftruncate($fp, 0);
                fseek($fp, 0);
                fwrite($fp, (string) max(0, (int) $n));
                fflush($fp);
                flock($fp, LOCK_UN);
            }
            fclose($fp);
            return true;
        }
        return false;
    }
    return true;
}

$rawMode = isset($_GET['raw']) && $_GET['raw'] !== '0';
$view    = isset($_GET['view']) && $_GET['view'] !== '0';
$inc     = isset($_GET['inc']) && $_GET['inc'] !== '0';
$reset   = isset($_GET['reset']) && $_GET['reset'] !== '0';
$set     = isset($_GET['set']) ? (int) $_GET['set'] : -1;

$count = read_count($counterFile);

if ($reset) {
    $count = 0;
    write_count($counterFile, $dataDir, $count);
} elseif ($set >= 0) {
    $count = $set;
    write_count($counterFile, $dataDir, $count);
} elseif ($inc || (!$view && !$rawMode)) {
    // Increment on normal page view/hit (or explicit ?inc=1).
    if (!is_dir($dataDir)) {
        @mkdir($dataDir, 0775, true);
    }
    $fp = @fopen($counterFile, 'c+');
    if ($fp) {
        if (@flock($fp, LOCK_EX)) {
            $current = 0;
            $contents = stream_get_contents($fp);
            if ($contents !== false && trim($contents) !== '') {
                $current = max(0, (int) trim($contents));
            }
            $next = $current + 1;
            ftruncate($fp, 0);
            fseek($fp, 0);
            $written = fwrite($fp, (string) $next);
            fflush($fp);
            @flock($fp, LOCK_UN);
            if ($written !== false) {
                $count = $next;
            } else {
                $count = $current;
            }
        } else {
            // No lock: fall back to read/write.
            $current = read_count($counterFile);
            $next = $current + 1;
            if (write_count($counterFile, $dataDir, $next)) {
                $count = $next;
            } else {
                $count = $current;
            }
        }
        fclose($fp);
    } else {
        // If file can't be opened with c+ (e.g. perms), try read then atomic write.
        $current = read_count($counterFile);
        $next = $current + 1;
        if (@file_put_contents($counterFile, (string) $next, LOCK_EX) !== false) {
            $count = $next;
        } else {
            $count = $current;
        }
    }
}

$formatted = str_pad((string) max(0, (int) $count), $digits, '0', STR_PAD_LEFT);

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
header('X-Accel-Expires: 0');
header('Surrogate-Control: no-store');

if ($rawMode) {
    header('Content-Type: text/plain; charset=UTF-8');
    echo $formatted;
    exit;
}

// --- Odometer-style SVG render ---
// Colors chosen to match the site's #1c1c1c background.
$cellW = 34;
$cellH = 44;
$gap   = 3;
$pad   = 12;
$gapY  = 20;

$odomW = $digits * $cellW + ($digits - 1) * $gap;
$width = $odomW + $pad * 2;
$height = $pad * 2 + $gapY + $cellH;
$labelY = $pad + 14;
$odomTop = $pad + $gapY;

header('Content-Type: image/svg+xml; charset=UTF-8');
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
?>
<svg xmlns="http://www.w3.org/2000/svg" width="<?php echo $width; ?>" height="<?php echo $height; ?>" role="img" aria-label="Visitor count <?php echo htmlspecialchars($formatted, ENT_QUOTES, 'UTF-8'); ?>">
  <rect x="1" y="1" width="<?php echo $width - 2; ?>" height="<?php echo $height - 2; ?>" rx="5" fill="#1c1c1c" stroke="#3a3a3a" stroke-width="2"/>
  <text x="<?php echo $width / 2; ?>" y="<?php echo $labelY; ?>" text-anchor="middle" font-family="'Courier New', monospace" font-size="11" letter-spacing="3" fill="#b0b0b0">visitors</text>
  <rect x="<?php echo $pad; ?>" y="<?php echo $odomTop; ?>" width="<?php echo $odomW; ?>" height="<?php echo $cellH; ?>" rx="3" fill="#141414" stroke="#3a3a3a" stroke-width="1"/>
<?php
for ($i = 0; $i < $digits; $i++) {
    $x = $pad + $i * ($cellW + $gap);
    $d = substr($formatted, $i, 1);
?>
  <rect x="<?php echo $x; ?>" y="<?php echo $odomTop + 2; ?>" width="<?php echo $cellW - 1; ?>" height="<?php echo $cellH - 4; ?>" rx="2" fill="#1a1a1a" stroke="#333333" stroke-width="1"/>
  <text x="<?php echo $x + ($cellW - 1) / 2; ?>" y="<?php echo $odomTop + $cellH - 8; ?>" text-anchor="middle" font-family="'Courier New', monospace" font-weight="bold" font-size="30" fill="#e8e8f2"><?php echo $d; ?></text>
<?php } ?>
</svg>
