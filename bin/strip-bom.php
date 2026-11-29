<?php
// 一次性工具：递归清除 UTF-8 BOM
$base = dirname(__DIR__);
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
$n = 0;
foreach ($it as $f) {
    if (!$f->isFile() || $f->getExtension() !== 'php') {
        continue;
    }
    $c = file_get_contents($f->getPathname());
    if (str_starts_with($c, "\xEF\xBB\xBF")) {
        file_put_contents($f->getPathname(), substr($c, 3));
        echo "cleaned: " . $f->getPathname() . PHP_EOL;
        $n++;
    }
}
echo "total: $n" . PHP_EOL;
