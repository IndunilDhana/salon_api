<?php

namespace App\Modules\Business\Catalog\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Infrastructure\Tenancy\TenantContext;
use App\Models\CatalogItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CatalogController extends Controller
{
    public function index(): array
    {
        return ['data' => CatalogItem::orderBy('type')->orderBy('name')->get()->map(fn (CatalogItem $item) => $this->itemData($item))];
    }

    public function suggestions(Request $request): array
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(['service', 'product', 'job_title'])],
            'q' => ['required', 'string', 'min:2', 'max:120'],
        ]);
        $prefix = Str::lower(trim($data['q']));

        return ['data' => DB::connection('central')->table('catalog_suggestions')
            ->where('type', $data['type'])
            ->where('normalized_name', 'like', $prefix . '%')
            ->orderByDesc('usage_count')
            ->orderBy('name')
            ->limit(8)
            ->pluck('name')];
    }

    public function store(Request $request): JsonResponse
    {
        $item = CatalogItem::create($this->validated($request));
        $this->recordSuggestion($item->type, $item->name);

        return response()->json(['data' => $this->itemData($item)], 201);
    }

    public function update(Request $request, string $id): array
    {
        $item = CatalogItem::findOrFail($id);
        $previousType = $item->type;
        $previousName = $item->name;
        $item->update($this->validated($request, $id));
        if ($item->type !== $previousType || $item->name !== $previousName) {
            $this->recordSuggestion($item->type, $item->name);
        }

        return ['data' => $this->itemData($item)];
    }

    private function recordSuggestion(string $type, string $name): void
    {
        $normalizedName = Str::lower(trim($name));
        $now = now();
        $suggestions = DB::connection('central')->table('catalog_suggestions');
        $suggestions->insertOrIgnore([
            'type' => $type,
            'name' => trim($name),
            'normalized_name' => $normalizedName,
            'usage_count' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $suggestions->where('type', $type)->where('normalized_name', $normalizedName)
            ->increment('usage_count', 1, ['name' => trim($name), 'updated_at' => $now]);
    }

    private function validated(Request $request, ?string $id = null): array
    {
        $update = $id !== null;
        $presence = $update ? 'sometimes' : 'required';
        $data = $request->validate([
            'type' => [$presence, Rule::in(['service', 'product'])],
            'name' => [$presence, 'string', 'max:120'],
            'price_minor' => [$presence, 'integer', 'min:0', 'max:100000000000'],
            'active' => ['sometimes', 'boolean'],
            'tenant_id' => ['prohibited'],
        ]);
        if (isset($data['name'])) {
            $data['name'] = trim($data['name']);
            if ($data['name'] === '') {
                throw ValidationException::withMessages(['name' => ['Enter a service or product name.']]);
            }

            $tenantId = app(TenantContext::class)->id();
            $type = $data['type'] ?? ($id ? CatalogItem::where('id', $id)->value('type') : null);

            $query = CatalogItem::where('tenant_id', $tenantId)
                ->whereRaw('LOWER(name) = ?', [Str::lower($data['name'])]);
            if ($type) {
                $query->where('type', $type);
            }
            if ($id) {
                $query->where('id', '!=', $id);
            }
            if ($query->exists()) {
                throw ValidationException::withMessages([
                    'name' => ["A {$type} with this name already exists in this salon."],
                ]);
            }
        }

        return $data;
    }

    private function itemData(CatalogItem $item): array
    {
        return $item->only(['id', 'type', 'name', 'price_minor', 'active']);
    }
}
