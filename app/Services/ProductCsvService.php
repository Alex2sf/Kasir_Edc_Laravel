<?php

namespace App\Services;

use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Impor / ekspor / template data barang dalam format CSV.
 * Nama kolom sama dengan kolom tabel `products` supaya file hasil ekspor bisa diedit lalu diimpor ulang.
 */
class ProductCsvService
{
    public const COLUMNS = ['barcode', 'name', 'category', 'hpp', 'sell_price', 'stock', 'min_stock', 'wholesale_price', 'wholesale_min_qty'];

    private const MAX_ROWS = 2000;

    /** Baris pertama yang dipindai untuk mencari header (file Excel sering diberi baris petunjuk di atas). */
    private const HEADER_SCAN_LINES = 15;

    /**
     * Nama kolom lain yang maknanya sama dengan kolom database, setelah dinormalisasi
     * (huruf kecil, tanpa spasi/simbol). Urutan = prioritas jika ada beberapa kolom cocok.
     * Kolom yang tidak dikenal (IMEI, dll.) diabaikan.
     */
    private const ALIASES = [
        'barcode' => ['barcode', 'kodebarcode', 'kodebarang', 'kodeproduk'],
        'name' => ['name', 'nama', 'namaproduk', 'namabarang', 'produk', 'barang'],
        'category' => ['category', 'jenisproduk', 'jenisbarang', 'jenis', 'kategori'],
        'hpp' => ['hpp', 'hargabeli', 'hargamodal', 'modal'],
        'sell_price' => ['sellprice', 'hargajual', 'harga'],
        'stock' => ['stock', 'stok', 'jumlahstok'],
        'min_stock' => ['minstock', 'stokminimum', 'stokmin', 'minimalstok', 'minimumstok'],
        'wholesale_price' => ['wholesaleprice', 'hargagrosir', 'grosir'],
        'wholesale_min_qty' => ['wholesaleminqty', 'minimalgrosir', 'minimumgrosir', 'mingrosir', 'minimalbeligrosir'],
    ];

    public function template(): string
    {
        return $this->toCsv([
            ['8991001000011', 'Contoh Kartu Perdana 3GB', 'Kartu Perdana', 18000, 25000, 25, 5, 22000, 6],
            ['', 'Contoh Barang Tanpa Barcode', 'Umum', 3000, 5000, 10, 3, 0, 0],
        ]);
    }

    public function export(): string
    {
        $rows = Product::where('is_active', true)->orderBy('name')->get()->map(fn (Product $p) => [
            $p->barcode ?? '',
            $p->name,
            $p->category,
            (int) $p->hpp,
            (int) $p->sell_price,
            (int) $p->stock,
            (int) $p->min_stock,
            (int) $p->wholesale_price,
            (int) $p->wholesale_min_qty,
        ])->all();

        return $this->toCsv($rows);
    }

    /**
     * @return array{created:int, updated:int, warnings:list<string>}
     */
    public function import(string $content, User $user): array
    {
        $rows = $this->parse($content);
        $errors = [];
        $clean = [];
        $seenBarcodes = [];

        foreach ($rows as $line => $row) {
            $rowErrors = [];

            $name = trim((string) ($row['name'] ?? ''));
            if ($name === '') {
                $rowErrors[] = 'name kosong';
            } elseif (mb_strlen($name) > 150) {
                $rowErrors[] = 'name maksimal 150 karakter';
            }

            $barcode = trim((string) ($row['barcode'] ?? ''));
            if (mb_strlen($barcode) > 64) {
                $rowErrors[] = 'barcode maksimal 64 karakter';
            }
            if (preg_match('/^\d+([.,]\d+)?e\+?\d+$/i', $barcode)) {
                $rowErrors[] = "barcode {$barcode} rusak jadi bentuk ilmiah oleh Excel (format kolom Barcode sebagai Text lalu simpan ulang CSV)";
            } elseif ($barcode !== '') {
                if (isset($seenBarcodes[$barcode])) {
                    $rowErrors[] = "barcode {$barcode} dobel dengan baris {$seenBarcodes[$barcode]}";
                } else {
                    $seenBarcodes[$barcode] = $line;
                }
            }

            $category = trim((string) ($row['category'] ?? ''));
            if (mb_strlen($category) > 60) {
                $rowErrors[] = 'category maksimal 60 karakter';
            }

            $numbers = [];
            foreach (['hpp', 'sell_price', 'stock', 'min_stock', 'wholesale_price', 'wholesale_min_qty'] as $field) {
                $raw = trim((string) ($row[$field] ?? ''));
                if ($raw === '') {
                    $numbers[$field] = null;

                    continue;
                }
                $digits = preg_replace('/[\s.,]|^rp/i', '', $raw);
                if ($digits === '' || ! ctype_digit($digits)) {
                    $rowErrors[] = "{$field} harus angka bulat tidak negatif (isi: {$raw})";

                    continue;
                }
                $numbers[$field] = (int) $digits;
            }

            if ($rowErrors) {
                $errors[] = "Baris {$line}: ".implode(', ', $rowErrors);

                continue;
            }

            $clean[] = [
                'line' => $line,
                'barcode' => $barcode !== '' ? $barcode : null,
                'name' => $name,
                'category' => $category !== '' ? $category : null,
            ] + $numbers;
        }

        if ($errors) {
            $shown = array_slice($errors, 0, 10);
            $more = count($errors) > 10 ? ' (dan '.(count($errors) - 10).' baris lain)' : '';
            throw new UnprocessableEntityHttpException(
                'Impor dibatalkan, tidak ada data yang tersimpan. '.implode('; ', $shown).$more
            );
        }

        return DB::transaction(function () use ($clean, $user) {
            $created = 0;
            $updated = 0;
            $warnings = [];

            foreach ($clean as $row) {
                $product = null;
                if ($row['barcode'] !== null) {
                    $product = Product::where('barcode', $row['barcode'])->lockForUpdate()->first();
                } else {
                    $product = Product::whereRaw('LOWER(name) = ?', [mb_strtolower($row['name'])])
                        ->orderByDesc('is_active')
                        ->lockForUpdate()
                        ->first();
                }

                // Grosir di bawah modal hampir pasti salah ketik: barang tetap masuk, harga grosirnya tidak dipakai.
                $hppNow = $row['hpp'] ?? (int) ($product->hpp ?? 0);
                if ($row['wholesale_price'] > 0 && $row['wholesale_price'] < $hppNow) {
                    $warnings[] = "Baris {$row['line']} {$row['name']}: harga grosir {$row['wholesale_price']} di bawah modal {$hppNow}, grosir tidak dipakai";
                    $row['wholesale_price'] = null;
                    $row['wholesale_min_qty'] = null;
                } elseif ($row['wholesale_price'] > 0 && ! ($row['wholesale_min_qty'] ?? $product?->wholesale_min_qty)) {
                    $warnings[] = "Baris {$row['line']} {$row['name']}: minimal grosir kosong, grosir belum aktif";
                }

                if ($product) {
                    $updates = ['name' => $row['name'], 'is_active' => true];
                    if ($row['barcode'] !== null) {
                        $updates['barcode'] = $row['barcode'];
                    }
                    if ($row['category'] !== null) {
                        $updates['category'] = $row['category'];
                    }
                    if ($row['hpp'] !== null) {
                        $updates['hpp'] = $row['hpp'];
                    }
                    if ($row['sell_price'] !== null) {
                        $updates['sell_price'] = $row['sell_price'];
                    }
                    if ($row['min_stock'] !== null) {
                        $updates['min_stock'] = $row['min_stock'];
                    }
                    if ($row['wholesale_price'] !== null) {
                        $updates['wholesale_price'] = $row['wholesale_price'];
                    }
                    if ($row['wholesale_min_qty'] !== null) {
                        $updates['wholesale_min_qty'] = $row['wholesale_min_qty'];
                    }

                    $stockBefore = (int) $product->stock;
                    if ($row['stock'] !== null && $row['stock'] !== $stockBefore) {
                        $updates['stock'] = $row['stock'];
                        StockMovement::create([
                            'product_id' => $product->id,
                            'type' => 'OPNAME',
                            'qty_change' => $row['stock'] - $stockBefore,
                            'stock_before' => $stockBefore,
                            'stock_after' => $row['stock'],
                            'unit_cost' => (int) ($updates['hpp'] ?? $product->hpp),
                            'notes' => 'Impor data barang',
                            'created_by' => $user->id,
                        ]);
                    }

                    $product->update($updates);
                    $updated++;

                    continue;
                }

                $stock = $row['stock'] ?? 0;
                $hpp = $row['hpp'] ?? 0;
                $product = Product::create([
                    'barcode' => $row['barcode'],
                    'name' => $row['name'],
                    'category' => $row['category'] ?? 'Umum',
                    'hpp' => $hpp,
                    'sell_price' => $row['sell_price'] ?? 0,
                    'stock' => $stock,
                    'min_stock' => $row['min_stock'] ?? 5,
                    'wholesale_price' => $row['wholesale_price'] ?? 0,
                    'wholesale_min_qty' => $row['wholesale_min_qty'] ?? 0,
                    'is_active' => true,
                ]);

                if ($stock > 0) {
                    StockMovement::create([
                        'product_id' => $product->id,
                        'type' => 'RESTOCK',
                        'qty_change' => $stock,
                        'stock_before' => 0,
                        'stock_after' => $stock,
                        'unit_cost' => $hpp,
                        'notes' => 'Stok awal dari impor data barang',
                        'created_by' => $user->id,
                    ]);
                }
                $created++;
            }

            return ['created' => $created, 'updated' => $updated, 'warnings' => $warnings];
        });
    }

    /**
     * @return array<int, array<string, string>> baris data, kunci = nomor baris di file
     */
    private function parse(string $content): array
    {
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;
        if (! mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }

        // Pemisah dipilih dari baris yang paling banyak mengandung pemisah (biasanya baris header).
        $delimiter = ',';
        $best = 0;
        foreach ([',', ';', "\t"] as $candidate) {
            $max = 0;
            foreach (array_slice(preg_split('/\r\n|\r|\n/', $content) ?: [], 0, self::HEADER_SCAN_LINES) as $l) {
                $max = max($max, substr_count($l, $candidate));
            }
            if ($max > $best) {
                $best = $max;
                $delimiter = $candidate;
            }
        }

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $content);
        rewind($handle);

        $map = null; // indeks kolom file => nama kolom database
        $rows = [];
        $line = 0;
        while (($cells = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
            $line++;
            if ($cells === [null] || count(array_filter($cells, fn ($c) => trim((string) $c) !== '')) === 0) {
                continue;
            }

            if ($map === null) {
                $map = $this->mapHeader($cells);
                if ($map === null) {
                    if ($line >= self::HEADER_SCAN_LINES) {
                        fclose($handle);
                        throw new UnprocessableEntityHttpException(
                            'Header tidak dikenali. Kolom nama barang (name / Nama Produk) wajib ada. Unduh "Format Impor" sebagai contoh.'
                        );
                    }

                    continue; // baris petunjuk di atas header
                }

                continue;
            }

            if (count($rows) >= self::MAX_ROWS) {
                fclose($handle);
                throw new UnprocessableEntityHttpException('Maksimal '.self::MAX_ROWS.' baris per impor.');
            }

            $assoc = [];
            foreach ($map as $i => $col) {
                $assoc[$col] = $this->unescapeCell((string) ($cells[$i] ?? ''));
            }
            $rows[$line] = $assoc;
        }
        fclose($handle);

        if ($map === null) {
            throw new UnprocessableEntityHttpException(
                'Header tidak dikenali. Kolom nama barang (name / Nama Produk) wajib ada. Unduh "Format Impor" sebagai contoh.'
            );
        }

        if (! $rows) {
            throw new UnprocessableEntityHttpException('File kosong, tidak ada baris barang untuk diimpor.');
        }

        return $rows;
    }

    /**
     * Cocokkan sel header dengan kolom database lewat ALIASES.
     *
     * @return array<int, string>|null indeks kolom => nama kolom database; null jika bukan baris header (tidak ada kolom nama)
     */
    private function mapHeader(array $cells): ?array
    {
        $normalized = [];
        foreach ($cells as $i => $cell) {
            $normalized[$i] = preg_replace('/[^a-z0-9]/', '', strtolower(trim((string) $cell)));
        }

        $map = [];
        foreach (self::ALIASES as $column => $aliases) {
            foreach ($aliases as $alias) {
                $index = array_search($alias, $normalized, true);
                if ($index !== false && ! isset($map[$index])) {
                    $map[$index] = $column;

                    break;
                }
            }
        }

        return in_array('name', $map, true) ? $map : null;
    }

    private function toCsv(array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, self::COLUMNS, ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($handle, array_map(fn ($v) => $this->escapeCell($v), $row), ',', '"', '');
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return "\xEF\xBB\xBF".$csv;
    }

    /** Cegah formula injection saat file dibuka di Excel. */
    private function escapeCell(mixed $value): mixed
    {
        if (is_string($value) && $value !== '' && in_array($value[0], ['=', '+', '-', '@'], true)) {
            return "'".$value;
        }

        return $value;
    }

    private function unescapeCell(string $value): string
    {
        return preg_match("/^'[=+\-@]/", $value) ? substr($value, 1) : $value;
    }
}
