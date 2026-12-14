{{-- Document Category Tabs + Folder Navigation --}}
@php
    $role = '';
    if (request()->routeIs('faculty.*')) $role = 'faculty';
    elseif (request()->routeIs('coordinator.*')) $role = 'coordinator';
    elseif (request()->routeIs('dean.*')) $role = 'dean';
    $docsRoute = $role . '.documents';
    $canUpload = in_array($role, ['faculty', 'coordinator', 'dean']);
    $documentViewer = auth()->user();
    $browseMode = request('browse', 'folder');
    if (!in_array($browseMode, ['folder', 'recent', 'favorites', 'shared'], true)) {
        $browseMode = 'folder';
    }
@endphp

<section id="folder-current-section" class="folder-current-section doc-workspace" tabindex="-1" aria-label="Document workspace">
    {{-- Category Tabs --}}
    @php
        $validTabs = $folderTree->map(fn($category) => $category->tabKey())->toArray();
        $activeTab = in_array($tab, $validTabs) ? $tab : ($validTabs[0] ?? '');
        $shareableCategoryTab = in_array($activeTab, ['teaching-guides', 'exam-questionnaires'], true);
        $shareableUploadTab = $shareableCategoryTab
            && $documentViewer && $documentViewer->canUploadSharedDocuments();
        $useItSubjectPicker = \App\Support\IteSubjects::shouldUseSubjectPicker($documentViewer, $shareableCategoryTab);
        $academicHierarchy = app(\App\Services\AcademicHierarchyService::class);
        $useCourseSelect = false;
        $customFoldersCategory = $folderTree->firstWhere('slug', \App\Models\Folder::CUSTOM_FOLDERS_SLUG);
        $isCustomFoldersTab = $activeTab === 'custom-folders';
        // Teaching Guides / Exam Questionnaires always use the Submission Board (no folder view).
        // Only document search/filter results fall back to the file list.
        $boardTab = \App\Services\SubmissionBoardService::supportsTab($activeTab);
        $showBoard = $boardTab && $browseMode === 'folder'
            && collect(request()->except(['tab', 'sem', 'view', 'browse', 'page', 'folder']))->filter(fn ($v) => $v !== null && $v !== '')->isEmpty();
    @endphp
    <nav class="category-tabs" aria-label="Document categories">
        @foreach($folderTree as $category)
            @php
                $tabSlug = $category->tabKey();
                $tabIcon = match ($tabSlug) {
                    'academics' => 'fa-book',
                    'event-letters' => 'fa-envelope-open-text',
                    'custom-folders' => 'fa-folder-plus',
                    'teaching-guides' => 'fa-book-open',
                    'exam-questionnaires' => 'fa-file-alt',
                    default => 'fa-certificate',
                };
            @endphp
            <a href="{{ route($docsRoute, ['tab' => $tabSlug]) }}"
               class="category-tab {{ $activeTab === $tabSlug ? 'active' : '' }}"
               @if($activeTab === $tabSlug) aria-current="page" @endif>
                <i class="fas {{ $tabIcon }} mr-2" aria-hidden="true"></i>
                {{ $category->display_name }}
                @if($category->document_category_id)
                    <small class="ml-1">({{ $category->managedCategory?->is_active ? ($category->is_private ? 'Personal' : 'Shared') : 'Inactive' }})</small>
                @endif
            </a>
        @endforeach
    </nav>

    @include('partials.documents-scopes')

    {{-- Breadcrumb Navigation (shown when inside a folder) --}}
    @if(($browseMode ?? 'folder') === 'folder' && isset($currentFolder) && $currentFolder && !$showBoard)
    <nav class="breadcrumb-nav" aria-label="Folder path">
        <a href="{{ route($docsRoute, ['tab' => $tab]) }}" class="breadcrumb-link">
            <i class="fas fa-home" aria-hidden="true"></i> All
        </a>
        @foreach($breadcrumbs as $ancestor)
            <span class="breadcrumb-separator" aria-hidden="true"><i class="fas fa-chevron-right"></i></span>
            <a href="{{ route($docsRoute, ['tab' => $tab, 'folder' => $ancestor->folder_id]) }}" class="breadcrumb-link">
                {{ $ancestor->display_name }}
            </a>
        @endforeach
        <span class="breadcrumb-separator" aria-hidden="true"><i class="fas fa-chevron-right"></i></span>
        <span class="breadcrumb-current" aria-current="location">{{ $currentFolder->display_name }}</span>
    </nav>
    @endif

    {{-- Folder Cards OR Leaf Folder Content --}}
    @php
        $displayFolders = collect();
        $isLeafFolder = false;
        $folderService = app(\App\Services\FolderService::class);
        if (isset($currentFolder) && $currentFolder) {
            $displayFolders = $folderService->getDisplayFolders($currentFolder, $documentViewer);
            $isLeafFolder = $displayFolders->isEmpty();
        } else {
            foreach ($folderTree as $category) {
                $tabSlug = $category->tabKey();
                if ($activeTab === $tabSlug) {
                    $displayFolders = $category->children;
                    break;
                }
            }
            if ($displayFolders->isNotEmpty()) {
                $displayFolders = $folderService->attachSubtreeDocumentCounts($displayFolders, $documentViewer);
            }
        }

        $isTypeLeafFolder = isset($currentFolder)
            && $currentFolder
            && $shareableCategoryTab
            && $academicHierarchy->isSemesterTypeLeafFolder($currentFolder);
        $isCourseFolder = isset($currentFolder)
            && $currentFolder
            && $academicHierarchy->isCourseSubfolder($currentFolder);
        if (isset($currentFolder) && $currentFolder) {
            $isCourseFolder = $isCourseFolder || $academicHierarchy->isCourseSubfolder($currentFolder);
            $isTypeLeafFolder = $isTypeLeafFolder && !$isCourseFolder;
            $isLeafFolder = $isCourseFolder || (!$isTypeLeafFolder && $displayFolders->isEmpty());
        }
        $isTgSemesterFolder = isset($currentFolder)
            && $currentFolder
            && $activeTab === 'teaching-guides'
            && $academicHierarchy->isTgSemesterFolder($currentFolder);
        $isTgSubjectFolder = isset($currentFolder)
            && $currentFolder
            && $academicHierarchy->isTgSubjectFolder($currentFolder);
        $isTgUploadLeaf = isset($currentFolder)
            && $currentFolder
            && $academicHierarchy->isTgUploadLeafFolder($currentFolder);

        $isEqSemesterFolder = isset($currentFolder)
            && $currentFolder
            && $activeTab === 'exam-questionnaires'
            && $academicHierarchy->isEqSemesterFolder($currentFolder);
        $isEqSubjectFolder = isset($currentFolder)
            && $currentFolder
            && $academicHierarchy->isEqSubjectFolder($currentFolder);
        $isEqAssessmentFolder = isset($currentFolder)
            && $currentFolder
            && $academicHierarchy->isEqAssessmentFolder($currentFolder);
        $isEqUploadLeaf = isset($currentFolder)
            && $currentFolder
            && $academicHierarchy->isEqUploadLeafFolder($currentFolder);

        if (isset($currentFolder) && $currentFolder && $activeTab === 'teaching-guides') {
            if ($isTgUploadLeaf) {
                $isLeafFolder = true;
            } elseif ($isTgSubjectFolder) {
                $isLeafFolder = false;
            } elseif ($isTgSemesterFolder) {
                $isLeafFolder = false;
            }
        }

        if (isset($currentFolder) && $currentFolder && $activeTab === 'exam-questionnaires') {
            if ($isEqUploadLeaf) {
                $isLeafFolder = true;
            } elseif ($isEqAssessmentFolder) {
                $isLeafFolder = false;
            } elseif ($isEqSubjectFolder) {
                $isLeafFolder = false;
            } elseif ($isEqSemesterFolder) {
                $isLeafFolder = false;
            }
        }

        $useCourseSelect = false;
        $useCourseFolderUpload = false;
        $useTgUploadLeaf = $isTgUploadLeaf && $shareableCategoryTab;
        $useEqUploadLeaf = $isEqUploadLeaf && $shareableCategoryTab;
        $isCustomSubfolder = isset($currentFolder) && $currentFolder && $currentFolder->isCustomSubfolder();
        if ($isCustomSubfolder) {
            $isLeafFolder = true;
            $displayFolders = collect();
        }

        $hideDocumentsList = isset($currentFolder)
            && $currentFolder
            && (
                $academicHierarchy->isSemesterTypeLeafFolder($currentFolder)
                || $isTgSemesterFolder
                || $isTgSubjectFolder
                || $isEqSemesterFolder
                || $isEqSubjectFolder
                || $isEqAssessmentFolder
            );

        $selectedCategory = $folderTree->first(function ($category) use ($activeTab) {
            return $category->tabKey() === $activeTab;
        });

        $explorerLevels = [];
        // Custom Folders root renders its own tiles; inside a custom folder only the files are shown.
        $skipExplorer = $isCustomFoldersTab && (!(isset($currentFolder) && $currentFolder) || $isCustomSubfolder);
        if ($browseMode === 'folder' && $selectedCategory && ! $skipExplorer) {
            $inFolder = isset($currentFolder) && $currentFolder
                && (int) $currentFolder->folder_id !== (int) $selectedCategory->folder_id;

            if (! $inFolder) {
                $explorerRow = $folderService->getDisplayFolders($selectedCategory, $documentViewer);
                $explorerSelectedId = null;
            } elseif ($displayFolders->isNotEmpty()) {
                $explorerRow = $displayFolders;
                $explorerSelectedId = null;
            } else {
                $explorerParent = collect($breadcrumbs ?? [])->last() ?: $selectedCategory;
                $explorerRow = $folderService->getDisplayFolders($explorerParent, $documentViewer);
                $explorerSelectedId = $currentFolder->folder_id;
            }

            if ($explorerRow->isNotEmpty()) {
                $explorerLevels[] = [
                    'heading' => '',
                    'folders' => $explorerRow,
                    'selected_id' => $explorerSelectedId,
                ];
            }
        }

        $showScopedDocuments = in_array($browseMode, ['recent', 'favorites', 'shared'], true);
        // Old folder links (?folder=) open the board on that folder's semester, term and cell.
        $boardFocus = $showBoard && isset($currentFolder) && $currentFolder
            ? app(\App\Services\SubmissionBoardService::class)->focusFor($currentFolder, $breadcrumbs ?? [])
            : ['semester' => null, 'term' => null, 'folder' => null];
        $board = $showBoard
            ? app(\App\Services\SubmissionBoardService::class)->build($documentViewer, $activeTab, $selectedCategory, $boardFocus['semester'] ?? request('sem'), $role)
            : null;
        $scopedDocuments = match ($browseMode) {
            'favorites' => collect($favoriteDocuments ?? [])->filter(),
            'shared' => app(\App\Services\DocumentShareService::class)->sharedWith(auth()->user()),
            default => collect($recentDocuments ?? [])->filter(),
        };
        $scopedHeading = ['favorites' => 'Favorite documents', 'shared' => 'Shared with me'][$browseMode] ?? 'Recent files';
        $scopedNote = ['favorites' => ' · Your starred files across folders and categories', 'shared' => ' · Files other people shared with you (view and download)'][$browseMode] ?? '';
    @endphp

    @if($showScopedDocuments)
        <section class="doc-current-files" aria-label="{{ $scopedHeading }}">
            <div class="doc-folder-head">
                <div>
                    <h2>{{ $scopedHeading }}</h2>
                    <p>{{ $scopedDocuments->count() }} {{ $scopedDocuments->count() === 1 ? 'document' : 'documents' }}{{ $scopedNote }}</p>
                </div>
            </div>
            @include('partials.documents-list-table', [
                'routePrefix' => $role,
                'documents' => $scopedDocuments,
                'isScopedList' => true,
            ])
        </section>
    @elseif($showBoard)
        @include('partials.submission-board')
    @else
    @if($boardTab)
    <div class="sboard-viewbar">
        <a href="{{ route($docsRoute, ['tab' => $tab]) }}" class="btn btn-secondary btn-sm"><i class="fas fa-arrow-left" aria-hidden="true"></i> Back to board</a>
    </div>
    @endif
    @include('partials.folder-explorer')

    @if($isTgSemesterFolder)
        {{-- TG: Semester → pick subject → auto-create Subject/TG/LB --}}
        <div class="px-6 py-4">
            <div class="text-sm text-gray-600 dark:text-gray-400 mb-4">
                <i class="fas fa-graduation-cap mr-1"></i>
                Select a subject to open its folder (TG and LB are created automatically).
            </div>

            @include('partials.tg-semester-subject-form')

            @if(empty($explorerLevels))
            <div class="folder-container-new flex gap-3 flex-wrap mt-4">
                @forelse($displayFolders as $folder)
                <div class="folder-card-new">
                    <a href="{{ route($docsRoute, ['tab' => $tab, 'folder' => $folder->folder_id]) }}" class="folder-card-link-new">
                        <div class="folder-icon-new" style="background-color: #028a0f; color: white;">
                            <i class="fas fa-folder"></i>
                        </div>
                                                <div class="folder-info-new">
                            <div class="folder-name-new">{{ $folder->folder_name }}</div>
                            @include('partials.folder-card-meta', ['folder' => $folder])
                        </div>
                    </a>
                </div>
                @empty
                <p class="text-sm text-gray-500 dark:text-gray-400 w-full py-4 text-center">
                    No subject folders yet. Choose a subject above to get started.
                </p>
                @endforelse
            </div>
            @endif
        </div>
    @elseif($isTgSubjectFolder)
        @if(empty($explorerLevels))
        <div class="px-6 py-4">
            <p class="text-sm text-gray-500 dark:text-gray-400">TG and LB folders are being prepared.</p>
        </div>
        @endif
    @elseif($isEqSemesterFolder)
        <div class="px-6 py-4">
            <div class="text-sm text-gray-600 dark:text-gray-400 mb-4">
                <i class="fas fa-graduation-cap mr-1"></i>
                Select a subject to open its folder (Prelims, Midterms, Finals, and TOS/TOQ are created automatically).
            </div>
            @include('partials.eq-semester-subject-form')
            @if(empty($explorerLevels))
            <p class="text-sm text-gray-500 dark:text-gray-400 mt-4">No subject folders yet. Choose a subject above to get started.</p>
            @endif
        </div>
    @elseif($isEqSubjectFolder)
        @if(empty($explorerLevels))
        <div class="px-6 py-4">
            <p class="text-sm text-gray-500 dark:text-gray-400">Assessment folders are being prepared.</p>
        </div>
        @endif
    @elseif($isEqAssessmentFolder)
        @if(empty($explorerLevels))
        <div class="px-6 py-4">
            <p class="text-sm text-gray-500 dark:text-gray-400">TOS and TOQ folders are being prepared.</p>
        </div>
        @endif
    @elseif($isTypeLeafFolder)
        {{-- Legacy type leaf: course folders + upload with course picker --}}
        <div class="px-6 py-4">
            <div class="flex items-center justify-between mb-4">
                <div class="text-sm text-gray-600 dark:text-gray-400">
                    <i class="fas fa-layer-group mr-1"></i> Open a course folder, or upload to create one
                </div>
            </div>


            @if(empty($explorerLevels))
            <div class="folder-container-new flex gap-3 flex-wrap mt-4">
                @forelse($displayFolders as $folder)
                <div class="folder-card-new">
                    <a href="{{ route($docsRoute, ['tab' => $tab, 'folder' => $folder->folder_id]) }}" class="folder-card-link-new">
                        <div class="folder-icon-new" style="background-color: #028a0f; color: white;">
                            <i class="fas fa-folder"></i>
                        </div>
                                                <div class="folder-info-new">
                            <div class="folder-name-new">{{ $folder->folder_name }}</div>
                            @include('partials.folder-card-meta', ['folder' => $folder])
                        </div>
                    </a>
                </div>
                @empty
                <p class="text-sm text-gray-500 dark:text-gray-400 w-full py-4 text-center">
                    No course folders yet. Upload a file and pick a course — a folder will be created automatically.
                </p>
                @endforelse
            </div>
            @endif
        </div>
    @elseif($isLeafFolder)
        {{-- LEAF FOLDER: Show upload button + documents --}}
        <div class="doc-folder-head doc-folder-head--toolbar">
            <div class="doc-folder-head__identity">
                <h2>@if($currentFolder->is_private)<i class="fas fa-lock" aria-hidden="true"></i> @endif{{ $currentFolder->folder_name }}</h2>
                @if($currentFolder->is_private)<p class="private-folder-label">Private — only you can access this folder</p>@endif
                <p>{{ $documents->total() }} {{ $documents->total() === 1 ? 'document' : 'documents' }}</p>
            </div>
            @if($canUpload)
            <div class="doc-folder-head__actions">
                @if(($isCustomSubfolder ?? false) && isset($currentFolder) && (int) $currentFolder->user_id === (int) auth()->id())
                @if(auth()->user()->isFaculty())
                <button type="button" class="btn btn-sm {{ $currentFolder->is_private ? 'btn-success' : 'bg-gray-200 text-gray-700' }}"
                        title="{{ $currentFolder->is_private ? 'Make folder public' : 'Make folder private' }}"
                        onclick="setFolderPrivacy({{ $currentFolder->folder_id }}, {{ $currentFolder->is_private ? 'false' : 'true' }}, @js($currentFolder->folder_name))">
                    <i class="fas {{ $currentFolder->is_private ? 'fa-lock-open' : 'fa-lock' }} mr-1"></i>
                    {{ $currentFolder->is_private ? 'Make Public' : 'Make Private' }}
                </button>
                @include('partials.ui.help', ['key' => 'privateFolder'])
                @endif
                <button type="button"
                        class="btn btn-sm bg-gray-200 dark:bg-gray-700 text-gray-700 dark:text-gray-300"
                        onclick="openRenameFolderModal({{ $currentFolder->folder_id }}, @js($currentFolder->folder_name), @js($currentFolder->color ?? '#028a0f'))">
                    <i class="fas fa-pen mr-1"></i> Rename Folder
                </button>
                <button type="button"
                        class="btn btn-sm btn-danger"
                        onclick="deleteFolder({{ $currentFolder->folder_id }}, @js($currentFolder->folder_name))">
                    <i class="fas fa-trash mr-1"></i> Delete Folder
                </button>
                @endif
                @if(!($isCustomSubfolder ?? false) && !($isTypeLeafFolder ?? false) && !($useCourseFolderUpload ?? false) && !($isTgUploadLeaf ?? false) && !($isTgSemesterFolder ?? false) && !($isTgSubjectFolder ?? false) && !($isEqUploadLeaf ?? false) && !($isEqSemesterFolder ?? false) && !($isEqSubjectFolder ?? false) && !($isEqAssessmentFolder ?? false))
                <button type="button" id="btnCreateFolder" onclick="toggleCreateSubfolder()" class="btn btn-primary doc-action-btn" aria-pressed="false">
                    <i class="fas fa-folder-plus mr-1"></i> Create Folder
                </button>
                @endif
            </div>
            @endif
        </div>
        {{-- Custom folders can't have subfolders, so this padded area stays hidden there. --}}
        <div class="{{ ($isCustomSubfolder ?? false) ? 'hidden' : 'px-6 py-4' }}">

            {{-- Create Subfolder Form --}}
            @if($canUpload)
            <form id="createSubfolderForm" class="hidden mb-4" style="border: 1px solid #e0e0e0; padding: 16px; background: #f9fafb;" onsubmit="return false;">
                @csrf
                <input type="hidden" name="parent_id" value="{{ $currentFolder->folder_id }}">
                <h4 class="text-sm font-bold mb-3 text-gray-700 dark:text-gray-300">
                    <i class="fas fa-folder-plus mr-1"></i> Create Subfolder in "{{ $currentFolder->folder_name }}"
                </h4>
                <div class="flex gap-3 items-end">
                    <div class="form-group mb-0 flex-1">
                        <label class="form-label">Folder Name *</label>
                        <input type="text" name="folder_name" class="form-control" placeholder="Enter folder name" required maxlength="13">
                    </div>
                    <button type="button" onclick="submitCreateSubfolder()" class="btn btn-primary" id="subfolderSubmitBtn">
                        <i class="fas fa-plus"></i> Create
                    </button>
                    <button type="button" onclick="toggleCreateSubfolder()" class="btn btn-sm bg-gray-200 dark:bg-gray-700 text-gray-700 dark:text-gray-300">
                        Cancel
                    </button>
                </div>
            </form>
            @endif


            @if($isTgUploadLeaf ?? false)
                @php
                    $pendingTgGuides = \App\Models\TeachingGuide::query()
                        ->where('folder_id', $currentFolder->folder_id)
                        ->where('status', 'pending')
                        ->when($role === 'faculty', fn ($q) => $q->where('user_id', auth()->id()))
                        ->orderByDesc('created_at')
                        ->get();
                @endphp
                @php
                    $tgViewRoute = match ($role) {
                        'faculty' => 'faculty.teaching-guides.view',
                        'coordinator' => 'coordinator.teaching-guides.view',
                        default => 'dean.teaching-guides.view',
                    };
                    $tgDownloadRoute = match ($role) {
                        'faculty' => 'faculty.teaching-guides.download',
                        'coordinator' => 'coordinator.teaching-guides.download',
                        default => 'dean.teaching-guides.download',
                    };
                @endphp
                @include('partials.pending-dean-approval', [
                    'items' => $pendingTgGuides,
                    'viewRoute' => $tgViewRoute,
                    'downloadRoute' => $tgDownloadRoute,
                ])
            @endif

            @if($isEqUploadLeaf ?? false)
                @php
                    $eqHierarchy = app(\App\Services\AcademicHierarchyService::class);
                    $eqSubjectLabel = $eqHierarchy->subjectLabelFromEqUploadFolder($currentFolder);
                    $eqExamType = $eqHierarchy->examTypeFromEqUploadFolder($currentFolder);
                    $eqSubmissionType = strtoupper(trim((string) $currentFolder->folder_name)) === 'TOS' ? 'tos' : 'toq';
                    $pendingEqQuery = \App\Models\ExamQuestionnaire::query()
                        ->where('status', 'pending')
                        ->where('subject', $eqSubjectLabel)
                        ->where('exam_type', $eqExamType)
                        ->where('submission_type', $eqSubmissionType);
                    if ($role === 'faculty') {
                        $pendingEqQuery->where('submitted_by', auth()->id());
                    }
                    $pendingEqItems = $pendingEqQuery->orderByDesc('created_at')->get();
                @endphp
                @php
                    $eqViewRoute = match ($role) {
                        'faculty' => 'faculty.exam-questionnaires.view',
                        'coordinator' => 'coordinator.exam-questionnaires.view',
                        default => 'dean.exam-questionnaires.view',
                    };
                    $eqDownloadRoute = match ($role) {
                        'faculty' => 'faculty.exam-questionnaires.download',
                        'coordinator' => 'coordinator.exam-questionnaires.download',
                        default => 'dean.exam-questionnaires.download',
                    };
                @endphp
                @include('partials.pending-dean-approval', [
                    'items' => $pendingEqItems,
                    'viewRoute' => $eqViewRoute,
                    'downloadRoute' => $eqDownloadRoute,
                ])
            @endif

        </div>
    @elseif($isCustomFoldersTab && !isset($currentFolder))
        {{-- CUSTOM FOLDERS ROOT: folder tiles with owner actions --}}
        <section class="doc-folders doc-folders--custom" aria-label="Custom folders">
            <div class="doc-folders__head">
                <h3 class="doc-folders__label">Folders</h3>
                @if($canUpload && $customFoldersCategory)
                <button type="button" id="btnCreateCustomFolder" onclick="toggleCreateCustomFolder()" class="doc-searchbar__control doc-folders__create" aria-pressed="false">
                    <i class="fas fa-plus" aria-hidden="true"></i> New folder
                </button>
                @endif
            </div>
            @if($canUpload && $customFoldersCategory)
            <form id="createCustomFolderForm" class="hidden doc-folders__create-form" onsubmit="return false;">
                @csrf
                <input type="hidden" name="parent_id" value="{{ $customFoldersCategory->folder_id }}">
                <label class="doc-searchbar__search">
                    <span class="sr-only">Folder name</span>
                    <input type="text" name="folder_name" placeholder="Folder name (max 13 characters)" required maxlength="13">
                </label>
                <button type="button" onclick="submitCreateCustomFolder()" class="btn btn-primary" id="customFolderSubmitBtn">Create</button>
                <button type="button" onclick="toggleCreateCustomFolder()" class="btn btn-secondary">Cancel</button>
                <span class="doc-folders__hint">Open a folder to upload files. Folders can't contain other folders.</span>
            </form>
            @endif
            <div class="doc-folders__grid">
                @forelse($displayFolders as $folder)
                @php
                    $ownsCustomFolder = (int) $folder->user_id === (int) auth()->id();
                    $folderCount = (int) ($folder->documents_count ?? 0);
                @endphp
                <div class="doc-folder-tile-wrap">
                    <a href="{{ route($docsRoute, ['tab' => $tab, 'folder' => $folder->folder_id]) }}" class="doc-folder-tile" title="{{ $folder->folder_name }}">
                        <i class="{{ $folder->is_private ? 'fas fa-lock' : 'far fa-folder' }} doc-folder-tile__icon" aria-hidden="true"></i>
                        <span class="doc-folder-tile__text">
                            <span class="doc-folder-tile__name">{{ $folder->folder_name }}</span>
                            <span class="doc-folder-tile__count">{{ $folderCount }} {{ $folderCount === 1 ? 'file' : 'files' }}{{ $folder->is_private ? ' · Private' : '' }}</span>
                        </span>
                    </a>
                    @if($ownsCustomFolder)
                    <div class="folder-card-action-wrap doc-folder-tile__menu">
                        <button type="button" class="folder-card-actions-trigger" data-folder-actions-trigger="{{ $folder->folder_id }}"
                                aria-label="Actions for {{ $folder->folder_name }}" aria-haspopup="menu" aria-expanded="false" aria-controls="folder-actions-{{ $folder->folder_id }}">
                            <i class="fas fa-ellipsis-v" aria-hidden="true"></i>
                        </button>
                        <div id="folder-actions-{{ $folder->folder_id }}" class="folder-card-action-popover" data-folder-actions-popover="{{ $folder->folder_id }}" role="menu" hidden>
                            @if(auth()->user()->isFaculty())
                            <button type="button" class="folder-card-action-item folder-card-action-item--privacy" role="menuitem"
                                    onclick="closeFolderActionPopovers();setFolderPrivacy({{ $folder->folder_id }},{{ $folder->is_private ? 'false' : 'true' }},@js($folder->folder_name))">
                                <i class="fas {{ $folder->is_private ? 'fa-lock-open' : 'fa-lock' }}" aria-hidden="true"></i>
                                <span>{{ $folder->is_private ? 'Make Public' : 'Make Private' }}</span>
                            </button>
                            @endif
                            <button type="button" class="folder-card-action-item" role="menuitem"
                                    onclick="closeFolderActionPopovers();openRenameFolderModal({{ $folder->folder_id }}, @js($folder->folder_name), @js($folder->color ?? '#028a0f'))">
                                <i class="fas fa-pen" aria-hidden="true"></i><span>Rename</span>
                            </button>
                            <button type="button" class="folder-card-action-item folder-card-action-item--danger" role="menuitem"
                                    onclick="closeFolderActionPopovers();deleteFolder({{ $folder->folder_id }}, @js($folder->folder_name))">
                                <i class="fas fa-trash" aria-hidden="true"></i><span>Delete</span>
                            </button>
                        </div>
                    </div>
                    @endif
                </div>
                @empty
                <p class="doc-folders__empty">No folders yet.{{ $canUpload ? ' Click New folder to create one.' : '' }}</p>
                @endforelse
            </div>
        </section>
    @else
        {{-- FOLDER CARDS --}}
        @if($isCustomFoldersTab && !isset($currentFolder) && $canUpload && $customFoldersCategory)
        <div class="px-6 py-3 flex flex-col gap-3 border-b border-gray-200 dark:border-gray-700">
            <div class="flex items-center justify-between gap-3 flex-wrap">
                <p class="text-sm text-gray-600 dark:text-gray-400 m-0">
                    <i class="fas fa-folder-plus mr-1"></i> Create a folder here, then open it to upload files. Nested folders are not allowed.
                </p>
                <button type="button" id="btnCreateCustomFolder" onclick="toggleCreateCustomFolder()" class="btn btn-primary doc-action-btn text-sm" aria-pressed="false">
                    <i class="fas fa-folder-plus mr-1"></i> Create Folder
                </button>
            </div>
            <form id="createCustomFolderForm" class="hidden" onsubmit="return false;">
                @csrf
                <input type="hidden" name="parent_id" value="{{ $customFoldersCategory->folder_id }}">
                <div class="flex gap-3 items-end flex-wrap">
                    <div class="form-group mb-0 flex-1 min-w-[12rem]">
                        <label class="form-label">Folder Name *</label>
                        <input type="text" name="folder_name" class="form-control" placeholder="Enter folder name" required maxlength="13">
                    </div>
                    <button type="button" onclick="submitCreateCustomFolder()" class="btn btn-primary" id="customFolderSubmitBtn">
                        <i class="fas fa-plus"></i> Create
                    </button>
                    <button type="button" onclick="toggleCreateCustomFolder()" class="btn bg-gray-200 dark:bg-gray-700 text-gray-700 dark:text-gray-300 text-sm">
                        Cancel
                    </button>
                </div>
            </form>
        </div>
        @endif
        @if($isCustomFoldersTab || empty($explorerLevels))
        <div class="folder-container-new px-6 py-4 flex gap-3 flex-wrap">
            @forelse($displayFolders as $folder)
            @php
                $ownsCustomFolder = $isCustomFoldersTab
                    && !isset($currentFolder)
                    && (int) $folder->user_id === (int) auth()->id();
            @endphp
            <div class="folder-card-new {{ $ownsCustomFolder ? 'folder-card-new--has-actions' : '' }} {{ (isset($folderFilter) && $folderFilter == $folder->folder_id) ? 'folder-card-active' : '' }}">
                <a href="{{ route($docsRoute, ['tab' => $tab, 'folder' => $folder->folder_id]) }}" class="folder-card-link-new">
                    <div class="folder-icon-new" style="background-color: #028a0f; color: white;">
                        <i class="fas {{ $folder->is_private ? 'fa-lock' : 'fa-folder' }}"></i>
                    </div>
                    <div class="folder-info-new">
                        <div class="folder-name-new">{{ $folder->folder_name }}</div>
                        @if($folder->is_private)<div class="private-folder-label">Private · only you</div>@endif
                        @include('partials.folder-card-meta', ['folder' => $folder])
                    </div>
                </a>
                @if($ownsCustomFolder)
                <div class="folder-card-action-wrap">
                    <button type="button"
                            class="folder-card-actions-trigger"
                            data-folder-actions-trigger="{{ $folder->folder_id }}"
                            aria-label="Actions for {{ $folder->folder_name }}"
                            aria-haspopup="menu"
                            aria-expanded="false"
                            aria-controls="folder-actions-{{ $folder->folder_id }}">
                        <i class="fas fa-ellipsis-v" aria-hidden="true"></i>
                    </button>
                    <div id="folder-actions-{{ $folder->folder_id }}"
                         class="folder-card-action-popover"
                         data-folder-actions-popover="{{ $folder->folder_id }}"
                         role="menu"
                         hidden>
                    @if(auth()->user()->isFaculty())
                    <button type="button" class="folder-card-action-item folder-card-action-item--privacy" role="menuitem"
                            onclick="closeFolderActionPopovers();setFolderPrivacy({{ $folder->folder_id }},{{ $folder->is_private ? 'false' : 'true' }},@js($folder->folder_name))">
                        <i class="fas {{ $folder->is_private ? 'fa-lock-open' : 'fa-lock' }}"></i>
                        <span>{{ $folder->is_private ? 'Make Public' : 'Make Private' }}</span>
                    </button>
                    @endif
                    <button type="button"
                            class="folder-card-action-item"
                            role="menuitem"
                            onclick="closeFolderActionPopovers();openRenameFolderModal({{ $folder->folder_id }}, @js($folder->folder_name), @js($folder->color ?? '#028a0f'))">
                        <i class="fas fa-pen" aria-hidden="true"></i>
                        <span>Rename</span>
                    </button>
                    <button type="button"
                            class="folder-card-action-item folder-card-action-item--danger"
                            role="menuitem"
                            onclick="closeFolderActionPopovers();deleteFolder({{ $folder->folder_id }}, @js($folder->folder_name))">
                        <i class="fas fa-trash" aria-hidden="true"></i>
                        <span>Delete</span>
                    </button>
                    </div>
                </div>
                @endif
            </div>
            @empty
            <div class="empty-state p-8 text-center w-full">
                <div class="empty-state-icon mb-3 text-4xl text-gray-300 dark:text-gray-600">
                    <i class="fas fa-folder-open"></i>
                </div>
                <div class="empty-state-text text-gray-600 dark:text-gray-400">No folders in this category.</div>
            </div>
            @endforelse
        </div>
        @endif
    @endif

        @php
            $customRootIdle = $isCustomFoldersTab && !isset($currentFolder)
                && collect(request()->except(['tab', 'browse', 'page']))->filter(fn ($v) => $v !== null && $v !== '')->isEmpty();
        @endphp
        @if($isLeafFolder)
            <section class="doc-current-files" aria-label="Documents in this folder">
                @include('partials.documents-filter-panel', ['documentsRoute' => $docsRoute, 'hideScope' => $isCustomSubfolder ?? false])
                @include('partials.documents-list-table', ['routePrefix' => $role, 'compactEmpty' => true, 'cleanActions' => $isCustomFoldersTab])
            </section>
        @elseif($customRootIdle)
            <section class="doc-current-files" aria-label="Documents in custom folders">
                @include('partials.documents-filter-panel', ['documentsRoute' => $docsRoute])
                <div class="doc-select-folder">
                    <p class="doc-select-folder__title">Select a folder to see its files</p>
                    <p class="doc-select-folder__text">You can upload once you are inside a folder.</p>
                </div>
            </section>
        @elseif(!($hideDocumentsList ?? false))
            <section class="doc-current-files" aria-label="Documents in this location">
                @include('partials.documents-filter-panel', [
                    'documentsRoute' => $docsRoute,
                ])
                @include('partials.documents-list-table', ['routePrefix' => $role, 'cleanActions' => $isCustomFoldersTab])
            </section>
        @endif
    @endif
</section>

@if($canUpload)
    @include('partials.document-upload-dialog')
    @include('partials.document-category-manager')
@endif

@if($canUpload && (($isLeafFolder ?? false) || ($isTypeLeafFolder ?? false)))
@push('scripts')
<script>
    function syncDocActionBtn(btnId, panelId) {
        const btn = document.getElementById(btnId);
        const panel = document.getElementById(panelId);
        if (!btn || !panel) return;
        const isOpen = panel.classList.contains('modal-overlay')
            ? panel.classList.contains('active')
            : !panel.classList.contains('hidden');
        btn.classList.toggle('is-active', isOpen);
        btn.setAttribute('aria-pressed', isOpen ? 'true' : 'false');
    }

    function toggleFolderUpload(forceOpen) {
        const modal = document.getElementById('folderUploadModal');
        if (!modal) return;
        const shouldOpen = typeof forceOpen === 'boolean'
            ? forceOpen
            : !modal.classList.contains('active');
        modal.classList.toggle('active', shouldOpen);
        modal.setAttribute('aria-hidden', shouldOpen ? 'false' : 'true');
        document.body.style.overflow = shouldOpen ? 'hidden' : '';
        syncDocActionBtn('btnFolderUpload', 'folderUploadModal');
        if (shouldOpen) {
            window.setTimeout(() => modal.querySelector('input:not([type="hidden"]), select, button')?.focus(), 0);
        } else {
            document.getElementById('btnFolderUpload')?.focus();
        }
    }

    document.getElementById('folderUploadModal')?.addEventListener('click', function (event) {
        if (event.target === this) toggleFolderUpload(false);
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && document.getElementById('folderUploadModal')?.classList.contains('active')) {
            toggleFolderUpload(false);
        }
    });

    function toggleCreateSubfolder() {
        const form = document.getElementById('createSubfolderForm');
        if (!form) return;
        form.classList.toggle('hidden');
        syncDocActionBtn('btnCreateFolder', 'createSubfolderForm');
    }

    async function submitCreateSubfolder() {
        const form = document.getElementById('createSubfolderForm');
        const btn = document.getElementById('subfolderSubmitBtn');
        const originalText = btn.innerHTML;
        const folderName = form.querySelector('[name="folder_name"]').value.trim();
        const parentId = form.querySelector('[name="parent_id"]').value;

        if (!folderName) { alert('Please enter a folder name.'); return; }

        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Creating...';

        try {
            const response = await fetch("{{ route($role . '.folders.store') }}", {
                method: 'POST',
                body: JSON.stringify({ folder_name: folderName, parent_id: parseInt(parentId) }),
                headers: {
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                }
            });

            const data = await response.json();
            if (response.ok && data.success) {
                showToast(data.message || 'Folder created!', 'success');
                setTimeout(() => window.location.reload(), 1000);
            } else {
                const errors = data.errors ? Object.values(data.errors).flat().join(', ') : (data.message || 'Failed to create folder.');
                showToast(errors, 'error');
                btn.disabled = false;
                btn.innerHTML = originalText;
            }
        } catch (error) {
            showToast('Error creating folder. Please try again.', 'error');
            btn.disabled = false;
            btn.innerHTML = originalText;
        }
    }

    function folderFileExtension(name) {
        const parts = (name || '').toLowerCase().split('.');
        return parts.length > 1 ? parts.pop() : '';
    }

    function folderFileMatchesType(file, docType) {
        const ext = folderFileExtension(file.name);
        if (docType === 'pdf') return ext === 'pdf';
        if (docType === 'word') return ext === 'doc' || ext === 'docx';
        if (docType === 'image') return ['jpg','jpeg','png','gif','webp'].includes(ext);
        return false;
    }

    function folderUploadSubmitBtn() {
        const form = document.getElementById('folderUploadForm');
        return form ? form.querySelector('button[type="submit"]') : null;
    }

    function resetFolderUploadSubmitBtn() {
        const btn = folderUploadSubmitBtn();
        if (!btn) return;
        btn.disabled = false;
        btn.innerHTML = btn.dataset.originalHtml || '<i class="fas fa-upload"></i> Upload';
    }

    function setFolderFileError(message) {
        const errEl = document.getElementById('folderFileError');
        if (!errEl) return;
        if (message) {
            errEl.textContent = message;
            errEl.classList.remove('hidden');
        } else {
            errEl.textContent = '';
            errEl.classList.add('hidden');
        }
    }

    function folderUploadFail(message) {
        setFolderFileError(message);
        resetFolderUploadSubmitBtn();
        if (typeof Swal !== 'undefined') {
            Swal.fire({
                icon: 'warning',
                title: 'Check your file',
                text: message,
                confirmButtonText: 'OK',
                confirmButtonColor: '#028a0f',
                customClass: { popup: 'swal-flat' },
                showClass: { popup: '' },
                hideClass: { popup: '' },
            });
        } else if (typeof showToast === 'function') {
            showToast(message, 'error');
        }
    }

    function applyFolderFileInputFiles(fileInput, fileList) {
        const dt = new DataTransfer();
        Array.from(fileList).slice(0, 3).forEach(f => dt.items.add(f));
        fileInput.files = dt.files;
        fileInput.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function validateFolderSelectedFiles(showMessage) {
        const docType = document.getElementById('folderDocType')?.value;
        const fileInput = document.getElementById('folderFileInput');
        if (!fileInput) return { ok: false, message: 'File input not found.' };

        if (!docType) {
            fileInput.value = '';
            setFolderFileError('');
            return { ok: false, message: 'Please select a Document Type first.' };
        }

        const files = Array.from(fileInput.files || []);
        if (files.length === 0) {
            setFolderFileError('');
            return { ok: false, message: 'Please choose at least one file.' };
        }

        const valid = [];
        const rejected = [];
        files.forEach(f => {
            if (folderFileMatchesType(f, docType)) valid.push(f);
            else rejected.push(f.name);
        });

        if (rejected.length) {
            applyFolderFileInputFiles(fileInput, valid);
            const typeLabel = docType === 'pdf' ? 'PDF (.pdf)' : docType === 'word' ? 'Word (.doc, .docx)' : 'Image (.jpg, .png, .gif, .webp)';
            const msg = valid.length
                ? 'Removed ' + rejected.join(', ') + '. Only ' + typeLabel + ' files are allowed.'
                : rejected[0] + ' is not allowed. Choose ' + typeLabel + ' only.';
            if (showMessage) {
                setFolderFileError(msg);
                if (typeof Swal !== 'undefined') {
                    Swal.fire({
                        icon: 'warning',
                        title: 'Wrong file type',
                        text: msg,
                        confirmButtonText: 'OK',
                        confirmButtonColor: '#028a0f',
                        customClass: { popup: 'swal-flat' },
                        showClass: { popup: '' },
                        hideClass: { popup: '' },
                    });
                } else if (typeof showToast === 'function') {
                    showToast(msg, 'error');
                }
            }
            return { ok: valid.length > 0, message: msg, files: valid };
        }

        if (valid.length > 3) {
            applyFolderFileInputFiles(fileInput, valid.slice(0, 3));
            const msg = 'Maximum 3 files per upload.';
            if (showMessage) {
                setFolderFileError(msg);
                if (typeof Swal !== 'undefined') {
                    Swal.fire({
                        icon: 'warning',
                        title: 'Too many files',
                        text: msg,
                        confirmButtonText: 'OK',
                        confirmButtonColor: '#028a0f',
                        customClass: { popup: 'swal-flat' },
                        showClass: { popup: '' },
                        hideClass: { popup: '' },
                    });
                } else if (typeof showToast === 'function') {
                    showToast(msg, 'error');
                }
            }
            return { ok: true, message: msg, files: valid.slice(0, 3) };
        }

        setFolderFileError('');
        return { ok: true, message: '', files: valid };
    }

    document.getElementById('folderDocType')?.addEventListener('change', function() {
        const fileInput = document.getElementById('folderFileInput');
        const fileHelp = document.getElementById('folderFileHelp');
        const type = this.value;

        if (!type) {
            fileInput.disabled = true;
            fileInput.value = '';
            fileInput.removeAttribute('accept');
            fileHelp.innerHTML = '<i class="fas fa-lock"></i> Select Document Type first &mdash; Max 10 MB per file';
            setFolderFileError('');
        } else if (type === 'pdf') {
            fileInput.disabled = false;
            fileInput.setAttribute('accept', '.pdf,application/pdf');
            fileHelp.innerHTML = '<i class="fas fa-file-pdf"></i> PDF files only &mdash; Max 10 MB';
            validateFolderSelectedFiles(true);
        } else if (type === 'word') {
            fileInput.disabled = false;
            fileInput.setAttribute('accept', '.doc,.docx,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document');
            fileHelp.innerHTML = '<i class="fas fa-file-word"></i> DOC, DOCX only &mdash; Max 10 MB';
            validateFolderSelectedFiles(true);
        } else if (type === 'image') {
            fileInput.disabled = false;
            fileInput.setAttribute('accept', '.jpg,.jpeg,.png,.gif,.webp,image/jpeg,image/png,image/gif,image/webp');
            fileHelp.innerHTML = '<i class="fas fa-file-image"></i> JPG, PNG, GIF, WebP &mdash; Max 10 MB';
            validateFolderSelectedFiles(true);
        }
        resetFolderUploadSubmitBtn();
    });

    document.getElementById('folderFileInput')?.addEventListener('change', function() {
        validateFolderSelectedFiles(true);
        resetFolderUploadSubmitBtn();
    });

    document.getElementById('folderUploadForm')?.addEventListener('submit', async function(e) {
        e.preventDefault();
        e.stopPropagation();

        const submitBtn = this.querySelector('button[type="submit"]');
        if (submitBtn && !submitBtn.dataset.originalHtml) {
            submitBtn.dataset.originalHtml = submitBtn.innerHTML;
        }

        const check = validateFolderSelectedFiles(true);
        if (!check.ok) {
            folderUploadFail(check.message || 'Please fix the selected files.');
            return;
        }

        @if($useItSubjectPicker && !$useCourseSelect)
        if (typeof folderSubjectPickerValidate === 'function' && !folderSubjectPickerValidate()) {
            resetFolderUploadSubmitBtn();
            return;
        }
        @endif

        @if($useCourseSelect)
        if (typeof folderCoursePickerValidate === 'function' && !folderCoursePickerValidate()) {
            resetFolderUploadSubmitBtn();
            return;
        }
        @endif

        @if($shareableUploadTab)
        if (typeof folderRecipientPickerValidate === 'function' && !folderRecipientPickerValidate()) {
            resetFolderUploadSubmitBtn();
            return;
        }
        @endif

        const originalText = submitBtn.dataset.originalHtml || submitBtn.innerHTML;
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Uploading...';

        try {
            const formData = new FormData(this);
            const response = await fetch(this.action, {
                method: 'POST',
                body: formData,
                headers: {
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                }
            });

            if (response.status === 429) {
                showToast('Upload limit reached! Try again later.', 'error');
                submitBtn.disabled = false;
                submitBtn.innerHTML = originalText;
                return;
            }

            const contentType = response.headers.get('content-type') || '';
            let data = {};
            if (contentType.includes('application/json')) {
                data = await response.json();
            } else {
                const text = await response.text();
                console.error('Upload non-JSON response', response.status, text.slice(0, 500));
                showToast('Upload failed (server returned ' + response.status + '). Check browser console or application logs.', 'error');
                submitBtn.disabled = false;
                submitBtn.innerHTML = originalText;
                return;
            }

            if (response.ok && data.success !== false) {
                showToast(data.message || 'Uploaded successfully!', 'success');
                setTimeout(() => window.location.reload(), 1500);
            } else {
                let msg = data.message || 'Upload failed';
                if (data.errors) {
                    const flat = Object.values(data.errors).flat();
                    if (flat.length) msg = flat.join(', ');
                }
                if (data.debug) {
                    console.error('Upload debug:', data.debug);
                    msg += ' (see console for details)';
                }
                console.error('Upload failed', response.status, data);
                showToast(msg, 'error');
                submitBtn.disabled = false;
                submitBtn.innerHTML = originalText;
            }
        } catch (error) {
            console.error('Upload request error', error);
            showToast('Upload error: ' + (error.message || 'network or server failure'), 'error');
            submitBtn.disabled = false;
            submitBtn.innerHTML = originalText;
        }
    });

</script>
@endpush
@endif

@if($isCustomFoldersTab && $canUpload)
@push('scripts')
<script>
    function toggleCreateCustomFolder() {
        const form = document.getElementById('createCustomFolderForm');
        const btn = document.getElementById('btnCreateCustomFolder');
        if (!form || !btn) return;
        form.classList.toggle('hidden');
        const isOpen = !form.classList.contains('hidden');
        btn.classList.toggle('is-active', isOpen);
        btn.setAttribute('aria-pressed', isOpen ? 'true' : 'false');
    }

    async function submitCreateCustomFolder() {
        const form = document.getElementById('createCustomFolderForm');
        const btn = document.getElementById('customFolderSubmitBtn');
        if (!form || !btn || btn.disabled) return;

        const originalText = btn.innerHTML;
        const folderName = form.querySelector('[name="folder_name"]').value.trim();
        const parentId = form.querySelector('[name="parent_id"]').value;

        if (!folderName) { alert('Please enter a folder name.'); return; }

        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Creating...';

        try {
            const response = await fetch("{{ route($role . '.folders.store') }}", {
                method: 'POST',
                body: JSON.stringify({ folder_name: folderName, parent_id: parseInt(parentId) }),
                headers: {
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                }
            });

            if (response.status === 429) {
                showToast('Please wait a few seconds before creating another folder.', 'error');
                btn.disabled = false;
                btn.innerHTML = originalText;
                return;
            }

            const data = await response.json();
            if (response.ok && data.success) {
                showToast(data.message || 'Folder created!', 'success');
                setTimeout(() => window.location.reload(), 1000);
            } else {
                const errors = data.errors ? Object.values(data.errors).flat().join(', ') : (data.message || 'Failed to create folder.');
                showToast(errors, 'error');
                btn.disabled = false;
                btn.innerHTML = originalText;
            }
        } catch (error) {
            showToast('Error creating folder. Please try again.', 'error');
            btn.disabled = false;
            btn.innerHTML = originalText;
        }
    }
</script>
@endpush
@endif

@if($canUpload)
@include('partials.folder-modals')
@endif

@push('scripts')
<script>
function closeFolderActionPopovers(exceptId) {
    document.querySelectorAll('[data-folder-actions-popover]').forEach(function (popover) {
        if (exceptId && String(popover.dataset.folderActionsPopover) === String(exceptId)) return;
        popover.hidden = true;
        popover.classList.remove('is-open', 'opens-upward');
        const trigger = document.querySelector('[data-folder-actions-trigger="' + popover.dataset.folderActionsPopover + '"]');
        if (trigger) trigger.setAttribute('aria-expanded', 'false');
    });
}

document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('[data-folder-actions-trigger]').forEach(function (trigger) {
        trigger.addEventListener('click', function (event) {
            event.preventDefault();
            event.stopPropagation();
            const folderId = trigger.dataset.folderActionsTrigger;
            const popover = document.querySelector('[data-folder-actions-popover="' + folderId + '"]');
            if (!popover) return;
            const willOpen = popover.hidden;
            closeFolderActionPopovers(willOpen ? folderId : null);
            if (!willOpen) return;

            popover.hidden = false;
            popover.classList.add('is-open');
            trigger.setAttribute('aria-expanded', 'true');
            if (popover.getBoundingClientRect().bottom > window.innerHeight - 12) {
                popover.classList.add('opens-upward');
            }
            popover.querySelector('[role="menuitem"]')?.focus();
        });
    });

    document.addEventListener('click', function (event) {
        if (!event.target.closest('.folder-card-action-wrap')) closeFolderActionPopovers();
    });

    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Escape') return;
        const openTrigger = document.querySelector('[data-folder-actions-trigger][aria-expanded="true"]');
        closeFolderActionPopovers();
        openTrigger?.focus();
    });
});
</script>
@endpush

@if(auth()->user()->isFaculty())
@push('scripts')
<script>
async function setFolderPrivacy(folderId, makePrivate, folderName) {
    const title = makePrivate ? 'Make folder private?' : 'Make folder public?';
    const message = makePrivate
        ? 'Existing shares will be removed. Only you will be able to find and open this folder.'
        : 'This folder will follow the standard access rules and can be shared again.';
    const privacyClass = makePrivate ? 'is-private' : 'is-public';
    const privacyIcon = makePrivate ? 'fa-lock' : 'fa-lock-open';

    if (typeof Swal !== 'undefined') {
        const confirmation = await Swal.fire({
            title: title,
            html: '<div class="swal-folder-privacy-body ' + privacyClass + '">' +
                '<div class="swal-folder-privacy-folder"><i class="fas ' + privacyIcon + '" aria-hidden="true"></i><span><small>Folder</small><strong data-privacy-folder-name></strong></span></div>' +
                '<p>' + message + '</p></div>',
            showCancelButton: true,
            confirmButtonText: makePrivate ? 'Make private' : 'Make public',
            cancelButtonText: 'Cancel',
            reverseButtons: true,
            focusCancel: true,
            buttonsStyling: false,
            customClass: {
                popup: 'swal-flat swal-folder-privacy',
                title: 'swal-folder-privacy-title',
                htmlContainer: 'swal-folder-privacy-content',
                actions: 'swal-folder-privacy-actions',
                confirmButton: 'swal-folder-privacy-confirm ' + privacyClass,
                cancelButton: 'swal-folder-privacy-cancel'
            },
            didOpen: function (popup) {
                const name = popup.querySelector('[data-privacy-folder-name]');
                if (name) name.textContent = folderName;
            }
        });

        if (!confirmation.isConfirmed) return;
    } else if (!confirm(title + '\n\n' + message)) {
        return;
    }

    const response = await fetch(@json(url('/folders')) + '/' + folderId + '/privacy', {
        method: 'PATCH',
        headers: {'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content, 'Accept':'application/json', 'Content-Type':'application/json'},
        body: JSON.stringify({private: makePrivate})
    });
    const data = await response.json();
    if (!response.ok) { showToast(data.message || 'Folder privacy could not be changed.', 'error'); return; }
    showToast(data.message, 'success');
    setTimeout(() => window.location.reload(), 700);
}
</script>
@endpush
@endif
