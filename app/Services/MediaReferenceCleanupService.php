<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * The definitive list of editable media references. Historical order snapshots
 * deliberately do not appear here: a past purchase must keep its snapshot.
 */
class MediaReferenceCleanupService
{
    /** Whether this URL is still used by a live editable record. */
    public function isReferenced(string $url): bool
    {
        foreach ($this->scalarColumns() as [$table, $column]) {
            if (DB::table($table)->where($column, $url)->exists()) return true;
        }
        foreach ($this->jsonColumns() as [$table, $column]) {
            foreach (DB::table($table)->orderBy('id')->cursor() as $row) {
                if ($this->containsUrl(json_decode((string) $row->{$column}, true), $url)) return true;
            }
        }
        foreach ($this->richTextColumns() as [$table, $column]) {
            if (DB::table($table)->where($column, 'like', '%'.$url.'%')->exists()) return true;
        }
        foreach (DB::table('site_settings')->orderBy('key')->cursor() as $row) {
            if ($this->containsUrl(json_decode((string) $row->payload, true), $url)) return true;
        }

        return false;
    }

    public function clear(string $url): void
    {
        DB::transaction(function () use ($url): void {
            $this->clearScalars($url);
            $this->clearJsonArrays($url);
            $this->clearRichText($url);
            $this->clearSettings($url);
        });
    }

    /**
     * Repoint every known media reference to a replacement URL. Unlike clear(),
     * this deliberately includes historical order image snapshots: replacing a
     * library asset is an explicit owner action to update that asset everywhere.
     */
    public function replace(string $oldUrl, string $newUrl): void
    {
        DB::transaction(function () use ($oldUrl, $newUrl): void {
            foreach ($this->replacementScalarColumns() as [$table, $column]) {
                DB::table($table)->where($column, $oldUrl)->update([$column => $newUrl]);
            }
            foreach ($this->replacementJsonColumns() as [$table, $column]) {
                $this->replaceJsonColumn($table, $column, $oldUrl, $newUrl);
            }
            foreach ($this->richTextColumns() as [$table, $column]) {
                DB::table($table)->where($column, 'like', '%'.$oldUrl.'%')->orderBy('id')->each(function ($row) use ($table, $column, $oldUrl, $newUrl): void {
                    DB::table($table)->where('id', $row->id)->update([$column => str_replace($oldUrl, $newUrl, (string) $row->{$column})]);
                });
            }
            DB::table('site_settings')->orderBy('key')->each(function ($row) use ($oldUrl, $newUrl): void {
                $payload = json_decode((string) $row->payload, true);
                $changed = false;
                $payload = $this->replaceUrl($payload, $oldUrl, $newUrl, $changed);
                if ($changed) {
                    DB::table('site_settings')->where('key', $row->key)->update(['payload' => json_encode($payload), 'updated_at' => now()]);
                }
            });
        });
    }

    private function clearScalars(string $url): void
    {
        foreach ($this->scalarColumns() as [$table, $column]) {
            DB::table($table)->where($column, $url)->update([$column => null]);
        }
    }

    private function scalarColumns(): array
    {
        return [
            ['products', 'thumbnail'],
            ['product_variations', 'image_url'],
            ['homepage_banners', 'image'],
            ['homepage_banners', 'wide_image'],
            ['homepage_offer_blocks', 'image'],
            ['homepage_offer_blocks', 'mobile_image'],
            ['homepage_category_cards', 'image'],
            ['homepage_category_cards', 'mobile_image'],
            ['homepage_clients', 'logo'],
            ['homepage_clients', 'logo_dark'],
            ['product_categories', 'image'],
            ['product_categories', 'promo_image'],
            ['sellers', 'store_logo'],
            ['sellers', 'store_image'],
            ['sellers', 'seller_image'],
            ['sellers', 'kyc_document_url'],
            ['admins', 'image'],
            ['seller_staff', 'image'],
            ['resellers', 'image'],
            ['customers', 'profile_picture'],
            ['stores', 'logo'],
        ];
    }

    /** @return array<int, array{string, string}> */
    private function replacementScalarColumns(): array
    {
        return [
            ...$this->scalarColumns(),
            ['order_items', 'product_thumbnail'],
            ['order_items', 'variation_image'],
            ['order_items', 'line_image'],
        ];
    }

    private function clearJsonArrays(string $url): void
    {
        foreach ($this->jsonColumns() as [$table, $column]) {
            $this->rewriteJsonColumn($table, $column, $url);
        }
    }

    private function jsonColumns(): array
    {
        return [
            ['landing_pages', 'payload'],
            ['products', 'gallery'], ['products', 'videos'],
            ['reviews', 'images'], ['reviews', 'videos'],
            ['support_messages', 'attachments'],
            ['store_chat_messages', 'attachments'], ['return_requests', 'attachments'],
            ['seller_promotions', 'blocks'],
        ];
    }

    /** @return array<int, array{string, string}> */
    private function replacementJsonColumns(): array
    {
        return [
            ...$this->jsonColumns(),
            ['products', 'main_photos'],
            ['product_category_placements', 'photos'],
            ['order_items', 'product_gallery'],
            ['order_items', 'product_image_variants'],
        ];
    }

    private function clearRichText(string $url): void
    {
        foreach ($this->richTextColumns() as [$table, $column]) {
            DB::table($table)->where($column, 'like', '%'.$url.'%')->orderBy('id')->each(function ($row) use ($table, $column, $url): void {
                DB::table($table)->where('id', $row->id)->update([$column => str_replace($url, '', (string) $row->{$column})]);
            });
        }
    }

    private function richTextColumns(): array
    {
        return [['products', 'description'], ['product_categories', 'description'], ['product_collections', 'description']];
    }

    private function clearSettings(string $url): void
    {
        // JSON encoders may escape slashes, so SQL LIKE is not dependable.
        // These configuration rows are intentionally scanned and compared as
        // decoded values instead.
        DB::table('site_settings')->orderBy('key')->each(function ($row) use ($url): void {
            $payload = json_decode((string) $row->payload, true);
            $changed = false;
            $payload = $this->removeUrl($payload, $url, $changed);
            if ($changed) {
                DB::table('site_settings')->where('key', $row->key)->update(['payload' => json_encode($payload), 'updated_at' => now()]);
            }
        });
    }

    private function rewriteJsonColumn(string $table, string $column, string $url): void
    {
        // See clearSettings(): compare decoded JSON for exact URL values.
        DB::table($table)->orderBy('id')->each(function ($row) use ($table, $column, $url): void {
            $value = json_decode((string) $row->{$column}, true);
            $changed = false;
            $value = $this->removeUrl($value, $url, $changed);
            if ($changed) {
                DB::table($table)->where('id', $row->id)->update([$column => json_encode($value), 'updated_at' => now()]);
            }
        });
    }

    private function replaceJsonColumn(string $table, string $column, string $oldUrl, string $newUrl): void
    {
        DB::table($table)->orderBy('id')->each(function ($row) use ($table, $column, $oldUrl, $newUrl): void {
            $value = json_decode((string) $row->{$column}, true);
            $changed = false;
            $value = $this->replaceUrl($value, $oldUrl, $newUrl, $changed);
            if ($changed) {
                DB::table($table)->where('id', $row->id)->update([$column => json_encode($value), 'updated_at' => now()]);
            }
        });
    }

    /** Replaces exact scalar URL values only; text containing a URL is not modified here. */
    private function removeUrl(mixed $value, string $url, bool &$changed): mixed
    {
        if ($value === $url) {
            $changed = true;
            return null;
        }
        if (! is_array($value)) {
            return $value;
        }
        foreach ($value as $key => $item) {
            $value[$key] = $this->removeUrl($item, $url, $changed);
        }

        return array_is_list($value) ? array_values(array_filter($value, fn ($item) => $item !== null)) : $value;
    }

    private function replaceUrl(mixed $value, string $oldUrl, string $newUrl, bool &$changed): mixed
    {
        if ($value === $oldUrl) {
            $changed = true;
            return $newUrl;
        }
        if (! is_array($value)) return $value;
        foreach ($value as $key => $item) {
            $value[$key] = $this->replaceUrl($item, $oldUrl, $newUrl, $changed);
        }

        return $value;
    }

    private function containsUrl(mixed $value, string $url): bool
    {
        if ($value === $url) return true;
        if (! is_array($value)) return false;
        foreach ($value as $item) {
            if ($this->containsUrl($item, $url)) return true;
        }

        return false;
    }
}
