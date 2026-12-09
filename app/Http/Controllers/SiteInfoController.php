<?php

namespace App\Http\Controllers;

use App\Models\Admin;
use App\Models\SiteSetting;
use App\Models\Store;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SiteInfoController extends Controller
{
    public function show(): JsonResponse
    {
        $store = Store::primary();
        $fallbacks = [
            'name' => (string) ($store?->name ?? ''),
            'address' => (string) ($store?->store_address ?? ''),
            'helpline' => (string) ($store?->support_phone ?? ''),
            'email' => (string) ($store?->support_email ?? ''),
        ];
        $footer = array_replace([
            'name' => '', 'blurb' => '', 'address' => '', 'helpline' => '', 'email' => '', 'hours' => '',
            'copyright' => '', 'contactTitle' => '', 'locatorLabel' => '', 'locatorHref' => '/stores', 'helplineLabel' => '',
            'socials' => [], 'supportButtons' => [], 'footerColumns' => [],
        ], SiteSetting::find('footer')?->payload ?? []);

        foreach ($fallbacks as $field => $value) {
            $footer[$field] = blank($footer[$field] ?? null) ? $value : (string) $footer[$field];
        }

        return response()->json($footer);
    }

    public function update(Request $request): JsonResponse
    {
        $admin = $request->user();
        abort_unless($admin instanceof Admin, 403);
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:150'],
            'blurb' => ['nullable', 'string', 'max:2000'],
            'address' => ['nullable', 'string', 'max:300'],
            'helpline' => ['nullable', 'string', 'max:60'],
            'email' => ['nullable', 'email', 'max:150'],
            'hours' => ['nullable', 'string', 'max:150'],
            'copyright' => ['nullable', 'string', 'max:200'],
            'contactTitle' => ['required', 'string', 'max:80'],
            'locatorLabel' => ['required', 'string', 'max:80'],
            'locatorHref' => ['nullable', 'string', 'max:500'],
            'helplineLabel' => ['required', 'string', 'max:80'],
            'socials' => ['present', 'array', 'max:12'],
            'socials.*.id' => ['required', 'string', 'max:40', 'distinct'],
            'socials.*.platform' => ['required', Rule::in(['facebook', 'instagram', 'youtube', 'linkedin', 'tiktok', 'x', 'whatsapp', 'messenger', 'telegram', 'pinterest', 'threads'])],
            'socials.*.href' => ['nullable', 'string', 'max:500'],
            'socials.*.enabled' => ['required', 'boolean'],
            'supportButtons' => ['present', 'array', 'max:3'],
            'supportButtons.*.id' => ['required', Rule::in(['call', 'messenger', 'whatsapp']), 'distinct'],
            'supportButtons.*.href' => ['nullable', 'string', 'max:500'],
            'supportButtons.*.enabled' => ['required', 'boolean'],
            'footerColumns' => ['present', 'array', 'max:6'],
            'footerColumns.*.id' => ['required', 'string', 'max:40', 'distinct'],
            'footerColumns.*.title' => ['required', 'string', 'max:80'],
            'footerColumns.*.links' => ['present', 'array', 'max:20'],
            'footerColumns.*.links.*.label' => ['required', 'string', 'max:100'],
            'footerColumns.*.links.*.href' => ['required', 'string', 'max:500'],
        ]);
        foreach ($data['socials'] as $index => $social) {
            $data['socials'][$index]['href'] = (string) ($social['href'] ?? '');
            if ($social['enabled'] && empty($social['href'])) {
                throw ValidationException::withMessages(["socials.{$index}.href" => 'An enabled social icon needs a link.']);
            }
            if (! empty($social['href']) && ! preg_match('~^(https?://[^\\s]+|mailto:[^\\s]+|tel:[^\\s]+)$~i', $social['href'])) {
                throw ValidationException::withMessages(["socials.{$index}.href" => 'Use a full HTTP or HTTPS link, email, or phone link.']);
            }
        }
        foreach ($data['supportButtons'] as $index => $button) {
            $data['supportButtons'][$index]['href'] = (string) ($button['href'] ?? '');
            if ($button['enabled'] && empty($button['href'])) {
                throw ValidationException::withMessages(["supportButtons.{$index}.href" => 'An enabled support button needs a link or phone number.']);
            }
            if (! empty($button['href']) && $button['id'] !== 'call' && ! preg_match('~^https?://[^\\s]+$~i', $button['href'])) {
                throw ValidationException::withMessages(["supportButtons.{$index}.href" => 'Use a full HTTP or HTTPS link.']);
            }
        }
        foreach ($data['footerColumns'] as $columnIndex => $column) {
            foreach ($column['links'] as $linkIndex => $link) {
                if (! $this->safeHref($link['href'])) {
                    throw ValidationException::withMessages(["footerColumns.{$columnIndex}.links.{$linkIndex}.href" => 'Use an internal path or an HTTP or HTTPS link.']);
                }
            }
        }
        if (! empty($data['locatorHref']) && ! $this->safeHref($data['locatorHref'])) {
            throw ValidationException::withMessages(['locatorHref' => 'Use an internal path or an HTTP or HTTPS link.']);
        }
        foreach (['name', 'blurb', 'address', 'helpline', 'email', 'hours', 'copyright', 'locatorHref'] as $field) {
            $data[$field] = (string) ($data[$field] ?? '');
        }
        SiteSetting::updateOrCreate(['key' => 'footer'], ['payload' => $data]);

        return $this->show();
    }

    private function safeHref(string $href): bool
    {
        return (str_starts_with($href, '/') && ! str_starts_with($href, '//'))
            || (bool) preg_match('~^https?://[^\\s]+$~i', $href);
    }
}
