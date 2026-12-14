{{--
    Row actions for a document: ☆ favorite, View, and a "More" menu (resources/js/document-actions.js).
    Only the items this user may use are rendered; each keeps the existing handler and permission check.
    Expects: $document, $routePrefix, $canFavorite, $isFavorited, $favoriteRoute, $canRename, $canDelete,
    and optionally $canCopy, $canMove, $canForceDelete, $versionData, $canShare.
--}}
@php
    $docId = $document->document_id;
    $title = $document->document_title;
    $canCopy = $canCopy ?? false;
    $canMove = $canMove ?? false;
    $canForceDelete = $canForceDelete ?? false;
    $versionData = $versionData ?? null;
    $canShare = $canShare ?? false;
    $hasDanger = $canDelete || $canForceDelete;
@endphp
<div class="doc-actions" role="group" aria-label="Actions for {{ $title }}">
    @if($canFavorite)
    <button type="button"
            class="doc-actions__star doc-favorite-btn {{ $isFavorited ? 'is-favorited' : '' }}"
            title="{{ $isFavorited ? 'Remove from favorites' : 'Add to favorites' }}"
            aria-label="{{ $isFavorited ? 'Unfavorite' : 'Favorite' }} {{ $title }}"
            data-favorite-url="{{ route($favoriteRoute, $docId) }}"
            data-favorited="{{ $isFavorited ? '1' : '0' }}">
        <i class="{{ $isFavorited ? 'fas' : 'far' }} fa-star" aria-hidden="true"></i>
    </button>
    @endif
    <a href="{{ route($routePrefix . '.view-document', $docId) }}" class="doc-actions__view" target="_blank" rel="noopener noreferrer">View</a>
    <div class="doc-menu" data-doc-menu>
        <button type="button" class="doc-actions__more" data-doc-menu-toggle aria-haspopup="menu" aria-expanded="false" aria-controls="doc-menu-{{ $docId }}">
            More <i class="fas fa-chevron-down" aria-hidden="true"></i>
        </button>
        <div class="doc-menu__list" id="doc-menu-{{ $docId }}" role="menu" aria-label="More actions for {{ $title }}" hidden>
            <p class="doc-menu__label" aria-hidden="true">File</p>
            <a role="menuitem" class="doc-menu__item" href="{{ route($routePrefix . '.download-document', $docId) }}"><i class="fas fa-download" aria-hidden="true"></i>Download</a>
            @if($canRename)
            <button type="button" role="menuitem" class="doc-menu__item" onclick="openRenameDocumentModal({{ $docId }}, @js($title))"><i class="fas fa-pen" aria-hidden="true"></i>Edit</button>
            @endif
            @if($canCopy)
            <button type="button" role="menuitem" class="doc-menu__item" onclick="openCopyDocumentModal({{ $docId }}, @js(route($routePrefix.'.documents.copy', $docId)))"><i class="fas fa-copy" aria-hidden="true"></i>Duplicate</button>
            @endif
            @if($canMove)
            <button type="button" role="menuitem" class="doc-menu__item" onclick="openMoveDocumentModal({{ $docId }})"><i class="fas fa-folder-open" aria-hidden="true"></i>Move to folder</button>
            @endif
            @if($versionData)
            <button type="button" role="menuitem" class="doc-menu__item" data-doc-versions='@json($versionData)' aria-haspopup="dialog"><i class="fas fa-clock-rotate-left" aria-hidden="true"></i>Versions</button>
            @endif
            @if($canShare)
            <button type="button" role="menuitem" class="doc-menu__item" data-doc-share="{{ route('documents.share.show', $docId) }}" data-doc-share-update="{{ route('documents.share.update', $docId) }}" aria-haspopup="dialog"><i class="fas fa-user-plus" aria-hidden="true"></i>Share access</button>
            @endif
            @if($hasDanger)
            <hr class="doc-menu__divider">
            @endif
            @if($canDelete)
            <button type="button" role="menuitem" class="doc-menu__item doc-menu__item--danger" onclick="confirmDelete({{ $docId }})"><i class="fas fa-recycle" aria-hidden="true"></i>Move to Recycle Bin</button>
            @endif
            @if($canForceDelete)
            <button type="button" role="menuitem" class="doc-menu__item doc-menu__item--danger" data-impact-url="{{ route('dean.documents.delete-impact', $docId) }}" onclick="confirmPermanentDocument({{ $docId }}, this)"><i class="fas fa-trash-alt" aria-hidden="true"></i>Delete permanently</button>
            @endif
        </div>
    </div>
    @if($canDelete)
    <form id="delete-doc-{{ $docId }}" action="{{ route($routePrefix . '.delete-document', $docId) }}" method="POST" hidden>@csrf @method('DELETE')</form>
    @endif
    @if($canForceDelete)
    <form id="permanent-delete-doc-{{ $docId }}" action="{{ route('dean.documents.force-delete', $docId) }}" method="POST" hidden>@csrf @method('DELETE')</form>
    @endif
</div>
