<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OperationalTemplate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class OperationalTemplateController extends Controller
{
    private function canUseTemplates(?\App\Models\User $user): bool
    {
        return $user !== null && $user->hasAnyRole(['Agent', 'Management', 'Non-CSO']);
    }

    private function getTemplateExtension(OperationalTemplate $template): string
    {
        $origExt = strtolower(pathinfo((string)($template->original_filename ?? ''), PATHINFO_EXTENSION));
        if ($origExt !== '') {
            return $origExt;
        }
        return strtolower(pathinfo((string)($template->file_path ?? ''), PATHINFO_EXTENSION));
    }

    private function isPlainTextTemplate(OperationalTemplate $template): bool
    {
        return in_array($this->getTemplateExtension($template), ['txt', 'md'], true);
    }

    private function resolvePlainTextDownloadFilename(OperationalTemplate $template): string
    {
        $ext = $this->getTemplateExtension($template);
        if (!in_array($ext, ['txt', 'md'], true)) {
            $ext = 'txt';
        }
        $title = trim((string)($template->title ?? ''));
        $rawName = $title !== ''
            ? preg_replace('/\.(txt|md)$/i', '', $title) . '.' . $ext
            : ($template->original_filename ?: 'template.' . $ext);
        return str_replace(['"', "\r", "\n", '/', '\\'], '', basename($rawName)) ?: ('template.' . $ext);
    }

    private function htmlToPlainText(?string $html): string
    {
        $raw = (string)($html ?? '');
        if ($raw === '') {
            return '';
        }

        if ($raw === strip_tags($raw)) {
            return trim(str_replace(["\r\n", "\r"], "\n", $raw));
        }

        $lines = [];
        $prevEmpty = false;
        $pushLine = function (string $line) use (&$lines, &$prevEmpty): void {
            $cleaned = preg_replace('/[ \t]+$/u', '', str_replace("\u{00A0}", ' ', $line));
            if ($cleaned === '') {
                if (!$prevEmpty && !empty($lines)) {
                    $lines[] = '';
                    $prevEmpty = true;
                }
                return;
            }
            $lines[] = $cleaned;
            $prevEmpty = false;
        };

        $collectInline = null;
        $collectInline = function (\DOMNode $node) use (&$collectInline): string {
            if ($node->nodeType === XML_TEXT_NODE || $node->nodeType === XML_CDATA_SECTION_NODE) {
                return str_replace(["\r\n", "\r", "\n"], ' ', $node->nodeValue ?? '');
            }
            if ($node->nodeType !== XML_ELEMENT_NODE) {
                return '';
            }
            $tag = strtolower($node->nodeName);
            if ($tag === 'br') {
                return "\n";
            }
            $buf = '';
            foreach ($node->childNodes as $child) {
                $buf .= $collectInline($child);
            }
            return $buf;
        };

        $extractListItem = null;
        $extractListItem = function (\DOMElement $li) use (&$collectInline): string {
            $parts = [];
            foreach ($li->childNodes as $child) {
                if ($child->nodeType === XML_ELEMENT_NODE) {
                    $tag = strtolower($child->nodeName);
                    if (in_array($tag, ['p', 'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote'], true)) {
                        $txt = trim($collectInline($child));
                        if ($txt !== '') {
                            $parts[] = $txt;
                        }
                        continue;
                    }
                }
                $txt = trim($collectInline($child));
                if ($txt !== '') {
                    $parts[] = $txt;
                }
            }
            return implode(' ', $parts);
        };

        $walk = null;
        $walk = function (\DOMNode $node) use (&$walk, &$pushLine, &$collectInline, &$extractListItem): void {
            if ($node->nodeType !== XML_ELEMENT_NODE) {
                if ($node->nodeType === XML_TEXT_NODE) {
                    $t = trim($node->nodeValue ?? '');
                    if ($t !== '') {
                        $pushLine($t);
                    }
                }
                return;
            }

            $tag = strtolower($node->nodeName);
            if ($tag === 'hr') {
                $pushLine('---');
                return;
            }

            if ($tag === 'table') {
                /** @var \DOMElement $node */
                foreach ($node->getElementsByTagName('tr') as $tr) {
                    $cells = [];
                    foreach ($tr->childNodes as $cell) {
                        if ($cell->nodeType === XML_ELEMENT_NODE && in_array(strtolower($cell->nodeName), ['td', 'th'], true)) {
                            $val = trim(preg_replace('/\s+/u', ' ', $collectInline($cell)));
                            $cells[] = $val;
                        }
                    }
                    while (!empty($cells) && end($cells) === '') {
                        array_pop($cells);
                    }
                    if (!empty($cells)) {
                        $pushLine(implode("\t", $cells));
                    }
                }
                return;
            }

            if ($tag === 'ul' || $tag === 'ol') {
                /** @var \DOMElement $node */
                $startAttr = $node->getAttribute('start');
                $counter = ($tag === 'ol' && $startAttr !== '' && is_numeric($startAttr)) ? (int)$startAttr : 1;
                foreach ($node->childNodes as $child) {
                    if ($child->nodeType === XML_ELEMENT_NODE && strtolower($child->nodeName) === 'li') {
                        /** @var \DOMElement $child */
                        $prefix = $tag === 'ol' ? ($counter . '. ') : '- ';
                        $counter++;
                        $itemText = $extractListItem($child);
                        $pushLine($prefix . $itemText);
                    }
                }
                return;
            }

            if (in_array($tag, ['p', 'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'pre'], true)) {
                // Jika div pembungkus mengandung blok lain, telusuri anaknya langsung
                if ($tag === 'div') {
                    $hasBlockChild = false;
                    foreach ($node->childNodes as $child) {
                        if ($child->nodeType === XML_ELEMENT_NODE && in_array(strtolower($child->nodeName), ['p', 'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'table', 'blockquote', 'pre', 'hr'], true)) {
                            $hasBlockChild = true;
                            break;
                        }
                    }
                    if ($hasBlockChild) {
                        foreach ($node->childNodes as $child) {
                            $walk($child);
                        }
                        return;
                    }
                }

                $rawBlock = $tag === 'pre'
                    ? str_replace(["\r\n", "\r"], "\n", $node->textContent ?? '')
                    : $collectInline($node);
                $subLines = explode("\n", $rawBlock);
                if (count($subLines) === 1 && trim($subLines[0]) === '') {
                    $pushLine('');
                    return;
                }
                foreach ($subLines as $sub) {
                    $pushLine($sub);
                }
                return;
            }

            foreach ($node->childNodes as $child) {
                $walk($child);
            }
        };

        $dom = new \DOMDocument('1.0', 'UTF-8');
        $prevLibxml = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?><div>' . $raw . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($prevLibxml);

        $root = $dom->documentElement;
        if ($root) {
            foreach ($root->childNodes as $child) {
                $walk($child);
            }
        }

        while (!empty($lines) && end($lines) === '') {
            array_pop($lines);
        }

        return implode("\n", $lines);
    }

    private function syncPlainTextStorageFile(OperationalTemplate $template): void
    {
        if (!$template->file_path || !$this->isPlainTextTemplate($template)) {
            return;
        }
        $plainText = $this->htmlToPlainText($template->content);
        Storage::disk('public')->put($template->file_path, $plainText);
    }

    /**
     * Display a listing of operational templates.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$this->canUseTemplates($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Fitur ini khusus untuk role Agent, Management, atau Non-CSO.',
            ], 403);
        }

        $query = OperationalTemplate::query()->with('user:id,name,email');

        // Setiap agent mempunyai template nya sendiri-sendiri (jangan dishare)
        $query->where('user_id', $user->id);

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                  ->orWhere('category', 'like', "%{$search}%")
                  ->orWhere('content', 'like', "%{$search}%");
            });
        }

        if ($request->filled('category')) {
            $query->where('category', $request->input('category'));
        }

        $templates = $query->orderBy('updated_at', 'desc')->get();

        return response()->json([
            'success' => true,
            'data' => $templates,
        ]);
    }

    /**
     * Store a newly created operational template.
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$this->canUseTemplates($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Fitur ini khusus untuk role Agent, Management, atau Non-CSO.',
            ], 403);
        }

        // Jika upload file langsung (misal PDF patokan baku yang tidak boleh diubah formatnya)
        if ($request->hasFile('file')) {
            $request->validate([
                'file' => 'required|file|max:30720', // maks 30MB
                'title' => 'nullable|string|max:255',
                'category' => 'nullable|string|max:100',
                'content' => 'nullable|string',
            ]);

            $uploadedFile = $request->file('file');
            $originalFilename = $uploadedFile->getClientOriginalName();
            $ext = strtolower($uploadedFile->getClientOriginalExtension());
            $filename = Str::uuid()->toString() . '.' . $ext;

            Storage::disk('public')->putFileAs('operational_templates', $uploadedFile, $filename);
            $storedPath = 'operational_templates/' . $filename;

            $title = $request->filled('title') ? $request->input('title') : pathinfo($originalFilename, PATHINFO_FILENAME);
            $content = $request->input('content') ?: ($title ?: 'Dokumen PDF Patokan');
            $category = $request->input('category') ?: ($ext === 'pdf' ? 'SOP' : 'Umum');

            $template = OperationalTemplate::create([
                'user_id' => $user->id,
                'title' => $title,
                'category' => $category,
                'content' => $content,
                'original_filename' => $originalFilename,
                'file_path' => $storedPath,
                'is_shared' => false,
            ]);

            $template->load('user:id,name,email');

            return response()->json([
                'success' => true,
                'message' => 'Dokumen patokan berhasil diunggah tanpa mengubah format asli.',
                'data' => $template,
            ], 201);
        }

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'category' => 'nullable|string|max:100',
            'content' => 'required|string',
            'original_filename' => 'nullable|string|max:255',
            'file_path' => 'nullable|string|max:255',
        ]);

        $template = OperationalTemplate::create([
            'user_id' => $user->id,
            'title' => $validated['title'],
            'category' => $validated['category'] ?? 'Umum',
            'content' => $validated['content'],
            'original_filename' => $validated['original_filename'] ?? null,
            'file_path' => $validated['file_path'] ?? null,
            'is_shared' => false,
        ]);

        $template->load('user:id,name,email');

        return response()->json([
            'success' => true,
            'message' => 'Template operasional berhasil disimpan.',
            'data' => $template,
        ], 201);
    }

    /**
     * Display the specified operational template.
     */
    public function show(Request $request, OperationalTemplate $operationalTemplate): JsonResponse
    {
        $user = $request->user();

        if (!$this->canUseTemplates($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Fitur ini khusus untuk role Agent, Management, atau Non-CSO.',
            ], 403);
        }

        if ($operationalTemplate->user_id !== $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki akses ke template ini.',
            ], 403);
        }

        $operationalTemplate->load('user:id,name,email');

        return response()->json([
            'success' => true,
            'data' => $operationalTemplate,
        ]);
    }

    /**
     * Stream or download the original raw file (e.g. PDF benchmark).
     */
    public function file(Request $request, OperationalTemplate $operationalTemplate): BinaryFileResponse|JsonResponse|Response
    {
        $user = $request->user() ?: auth('sanctum')->user();
        if (!$user && $request->filled('token')) {
            $token = \Laravel\Sanctum\PersonalAccessToken::findToken($request->query('token'));
            if ($token) {
                $user = $token->tokenable;
            }
        }

        if (!$user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        if (!$this->canUseTemplates($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Fitur ini khusus untuk role Agent, Management, atau Non-CSO.',
            ], 403);
        }

        if ($operationalTemplate->user_id !== $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki akses ke dokumen ini.',
            ], 403);
        }

        if ($this->isPlainTextTemplate($operationalTemplate)) {
            $plainText = $this->htmlToPlainText($operationalTemplate->content);
            if ($operationalTemplate->file_path && Storage::disk('public')->exists($operationalTemplate->file_path)) {
                Storage::disk('public')->put($operationalTemplate->file_path, $plainText);
            }
            $downloadFilename = $this->resolvePlainTextDownloadFilename($operationalTemplate);
            $ext = $this->getTemplateExtension($operationalTemplate);
            $mimeType = $ext === 'md' ? 'text/markdown; charset=UTF-8' : 'text/plain; charset=UTF-8';
            $disposition = $request->boolean('download', false) ? 'attachment' : 'inline';

            return response($plainText, 200, [
                'Content-Type' => $mimeType,
                'Content-Disposition' => $disposition . '; filename="' . $downloadFilename . '"',
            ]);
        }

        if (!$operationalTemplate->file_path || !Storage::disk('public')->exists($operationalTemplate->file_path)) {
            return response()->json([
                'success' => false,
                'message' => 'File dokumen tidak ditemukan di server.',
            ], 404);
        }

        $fullPath = Storage::disk('public')->path($operationalTemplate->file_path);
        $filename = $operationalTemplate->original_filename ?: basename($fullPath) ?: 'dokumen.pdf';
        $safeFilename = str_replace(["\"", "\r", "\n"], '', basename($filename));
        $ext = strtolower(pathinfo($safeFilename, PATHINFO_EXTENSION));

        $mimeMap = [
            'pdf'  => 'application/pdf',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'doc'  => 'application/msword',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'xls'  => 'application/vnd.ms-excel',
            'csv'  => 'text/csv; charset=UTF-8',
            'txt'  => 'text/plain; charset=UTF-8',
            'md'   => 'text/markdown; charset=UTF-8',
        ];
        $mimeType = $mimeMap[$ext] ?? (@mime_content_type($fullPath) ?: 'application/octet-stream');
        $disposition = $request->boolean('download', false) ? 'attachment' : 'inline';

        return response()->file($fullPath, [
            'Content-Type' => $mimeType,
            'Content-Disposition' => $disposition . '; filename="' . $safeFilename . '"',
        ]);
    }

    /**
     * Update the specified operational template.
     */
    public function update(Request $request, OperationalTemplate $operationalTemplate): JsonResponse
    {
        $user = $request->user();

        if (!$this->canUseTemplates($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Fitur ini khusus untuk role Agent, Management, atau Non-CSO.',
            ], 403);
        }

        $isOwner = $operationalTemplate->user_id === $user->id;

        if (!$isOwner) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki hak untuk mengubah template ini.',
            ], 403);
        }

        // Dokumen patokan PDF bersifat baku dan tidak dapat diubah
        if (str_ends_with(strtolower($operationalTemplate->original_filename ?? ''), '.pdf')) {
            return response()->json([
                'success' => false,
                'message' => 'Dokumen patokan PDF bersifat baku dan tidak dapat diubah.',
            ], 422);
        }

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'category' => 'nullable|string|max:100',
            'content' => 'required|string',
            'original_filename' => 'nullable|string|max:255',
        ]);

        $operationalTemplate->update([
            'title' => $validated['title'],
            'category' => $validated['category'] ?? $operationalTemplate->category,
            'content' => $validated['content'],
            'original_filename' => $validated['original_filename'] ?? $operationalTemplate->original_filename,
            'is_shared' => false,
        ]);

        $this->syncPlainTextStorageFile($operationalTemplate);

        $operationalTemplate->load('user:id,name,email');

        return response()->json([
            'success' => true,
            'message' => 'Template operasional berhasil diperbarui.',
            'data' => $operationalTemplate,
        ]);
    }

    /**
     * Remove the specified operational template.
     */
    public function destroy(Request $request, OperationalTemplate $operationalTemplate): JsonResponse
    {
        $user = $request->user();

        if (!$this->canUseTemplates($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Fitur ini khusus untuk role Agent, Management, atau Non-CSO.',
            ], 403);
        }

        $isOwner = $operationalTemplate->user_id === $user->id;

        if (!$isOwner) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki hak untuk menghapus template ini.',
            ], 403);
        }

        if ($operationalTemplate->file_path && Storage::disk('public')->exists($operationalTemplate->file_path)) {
            Storage::disk('public')->delete($operationalTemplate->file_path);
        }

        $operationalTemplate->delete();

        return response()->json([
            'success' => true,
            'message' => 'Template operasional berhasil dihapus.',
        ]);
    }
}
