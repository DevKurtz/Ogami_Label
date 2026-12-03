<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LabelDesign;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class LabelDesignController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json($request->user()->labelDesigns()->latest()->get());
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'headers' => ['present', 'array', 'max:250'],
            'headers.*' => ['required', 'string', 'max:160'],
            'codeTypes' => ['required', 'array'],
            'codeTypes.*' => ['required', Rule::in(['barcode', 'qr', 'text', 'ignore'])],
            'template' => ['required', 'array'],
            'template.elements' => ['required', 'array', 'min:1', 'max:80'],
            'template.elements.*.id' => ['required', 'string', 'max:80'],
            'template.elements.*.name' => ['nullable', 'string', 'max:120'],
            'template.elements.*.type' => ['required', Rule::in(['text', 'barcode', 'qr', 'box'])],
            'template.elements.*.field' => ['nullable', 'string', 'max:160'],
            'template.elements.*.label' => ['nullable', 'string', 'max:160'],
            'template.elements.*.align' => ['nullable', Rule::in(['left', 'center', 'right'])],
            'template.elements.*.x' => ['required', 'numeric', 'min:0', 'max:760'],
            'template.elements.*.y' => ['required', 'numeric', 'min:0', 'max:535'],
            'template.elements.*.w' => ['required', 'numeric', 'min:20', 'max:760'],
            'template.elements.*.h' => ['required', 'numeric', 'min:8', 'max:535'],
            'template.elements.*.fontSize' => ['nullable', 'integer', 'min:8', 'max:64'],
        ]);
        $headers = array_values(array_map(fn ($header) => trim($header), $validated['headers']));
        $allowed = array_fill_keys($headers, true);
        foreach ($validated['template']['elements'] as $element) {
            $field = (string) ($element['field'] ?? '');
            if ($field !== '' && !isset($allowed[$field])) {
                return response()->json(['message' => 'Every design variable must exactly match a header in the workbook used to create this design.'], 422);
            }
        }
        $normalizedHeaders = array_map(fn ($header) => mb_strtolower(trim($header)), $headers);
        sort($normalizedHeaders, SORT_STRING);
        $signature = implode("\x1f", $normalizedHeaders);
        $design = $request->user()->labelDesigns()->updateOrCreate(
            ['name' => $validated['name'], 'header_signature' => $signature],
            ['headers' => $headers, 'code_types' => $validated['codeTypes'], 'template' => $validated['template']],
        );
        return response()->json($design, 201);
    }

    public function destroy(Request $request, LabelDesign $design): JsonResponse
    {
        $owned = $request->user()->labelDesigns()->whereKey($design->getKey())->firstOrFail();
        $owned->delete();
        return response()->json(['message' => 'Design deleted.']);
    }
}
