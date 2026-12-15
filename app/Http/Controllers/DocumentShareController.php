<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Services\DocumentShareService;
use Illuminate\Http\Request;

/** "Share access" modal endpoints. All rules live in DocumentShareService. */
class DocumentShareController extends Controller
{
    public function __construct(private DocumentShareService $shares)
    {
    }

    public function show(Request $request, int $document)
    {
        $file = Document::with('folder')->findOrFail($document);
        $reason = $this->shares->blockedReason($file, $request->user());
        abort_if($reason !== null, 403, $reason ?? '');

        return response()->json([
            'title' => $file->document_title,
            'people' => $this->shares->people($request->user()),
            'programs' => $this->shares->programChips(),
            'selected' => $this->shares->currentIds($file),
            'max' => DocumentShareService::MAX_PEOPLE,
        ]);
    }

    public function update(Request $request, int $document)
    {
        $data = $request->validate([
            'user_ids' => ['present', 'array', 'max:'.DocumentShareService::MAX_PEOPLE],
            'user_ids.*' => ['integer', 'distinct'],
        ]);
        $file = Document::with('folder')->findOrFail($document);
        $result = $this->shares->update($file, $request->user(), $data['user_ids']);

        return response()->json($result + [
            'message' => $result['total'] === 0
                ? 'Only you can see this file now.'
                : 'Access saved. '.$result['total'].' '.($result['total'] === 1 ? 'person has' : 'people have').' access.'.($result['added'] > 0 ? ' New people were notified.' : ''),
        ]);
    }
}
