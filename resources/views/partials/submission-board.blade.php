{{--
  Submission Board for Teaching Guides / Exam Questionnaires (one page instead of Semester → Course → Term → TOS/TOQ).
  Expects: $board (SubmissionBoardService::build), $docsRoute, $tab, $canUpload, $role.
--}}
@php
    $boardService = app(\App\Services\SubmissionBoardService::class);
    $semester = $board['semester'];
    $isEq = $board['tab'] === 'exam-questionnaires';
    $mineLabel = auth()->user()->isFaculty() ? 'My courses only' : 'With files only';
    $stateLabels = \App\Services\SubmissionBoardService::STATE_LABELS;
    $kindHeaders = \App\Services\SubmissionBoardService::KIND_HEADERS;
    $terms = $isEq ? \App\Services\AcademicHierarchyService::EQ_ASSESSMENT_FOLDERS : [];
    $defaultTerm = array_key_first($terms);
    $kinds = $board['columns'][0]['kinds'] ?? [];
    $boardUrl = route($docsRoute, array_filter(['tab' => $tab, 'sem' => $semester?->folder_id]));
    $cellData = collect($board['rows'])->flatMap(fn ($row) => collect($row['cells'])->mapWithKeys(fn ($cell) => [$cell['id'] => $cell]))->filter(fn ($cell) => $cell['count'] > 0);
    $banner = $board['banner'];
    $deadlines = $board['deadlines'] ?? collect();
    $deadlineItems = \App\Services\SubmissionDeadlineService::TAB_ITEMS[$board['tab']] ?? [];
    $deadlineShort = ['tg' => 'TG', 'lb' => 'LB', 'prelims' => 'Prelims', 'midterms' => 'Midterms', 'finals' => 'Finals'];
    $canSetDeadlines = $semester && !empty($board['schoolYear']) && !empty($board['termCode'])
        && \App\Services\SubmissionDeadlineService::canManage(auth()->user()) && \App\Services\SubmissionDeadlineService::available();
@endphp

<section class="sboard" aria-label="{{ $isEq ? 'Exam Questionnaires' : 'Teaching Guides' }} submission board"
         data-submission-board data-board-url="{{ $boardUrl }}" data-slot-url="{{ route('upload-destinations.slot') }}"
         data-tab="{{ $board['tab'] }}" @if($isEq) data-active-term="{{ $boardFocus['term'] ?? $defaultTerm }}" @endif
         data-focus-term="{{ $boardFocus['term'] ?? '' }}" data-focus-folder="{{ $boardFocus['folder'] ?? '' }}">
    <div class="sboard__toolbar">
        @if($board['semesters']->count() > 1)
        <nav class="sboard-seg" aria-label="Semester">
            @foreach($board['semesters'] as $sem)
                <a href="{{ route($docsRoute, ['tab' => $tab, 'sem' => $sem->folder_id]) }}"
                   class="{{ $semester && $sem->folder_id === $semester->folder_id ? 'is-active' : '' }}"
                   @if($semester && $sem->folder_id === $semester->folder_id) aria-current="page" @endif
                   title="{{ $sem->folder_name }}">{{ $boardService->semesterLabel($sem) }}</a>
            @endforeach
        </nav>
        @elseif($semester)
            <span class="sboard-seg sboard-seg--single"><span class="is-active">{{ $boardService->semesterLabel($semester) }}</span></span>
        @endif
        <label class="sboard__search">
            <span class="sr-only">Search courses</span>
            <i class="fas fa-search" aria-hidden="true"></i>
            <input type="search" data-board-search placeholder="Search course code or title…" autocomplete="off">
        </label>
        <label class="sboard__check"><input type="checkbox" data-board-mine> {{ $mineLabel }}</label>
    </div>

    <div class="sboard__inner">
    @if($banner !== [])
    <div class="sboard-banner" role="status" data-board-banner>
        <div class="sboard-banner__text">
            <p class="sboard-banner__title">Revision requested: <span data-banner-where>{{ $banner[0]['where'] }}</span></p>
            <p class="sboard-banner__note" data-banner-note>
                @if($banner[0]['location'])<strong>{{ $banner[0]['location'] }}:</strong> @endif{{ $banner[0]['body'] }} <span class="sboard-banner__by">({{ $banner[0]['by'] }})</span>
            </p>
        </div>
        <div class="sboard-banner__actions">
            @if(count($banner) > 1)
            <span class="sboard-banner__count" data-banner-count>1 of {{ count($banner) }}</span>
            <button type="button" class="btn btn-secondary btn-sm" data-banner-next>Next <i class="fas fa-chevron-right" aria-hidden="true"></i></button>
            @endif
            <button type="button" class="btn btn-sm sboard-banner__btn" data-banner-revise>Upload revised version</button>
        </div>
    </div>
    <script type="application/json" id="submissionBoardBanner">@json($banner)</script>
    @endif

    @if($semester && ($deadlines->isNotEmpty() || $canSetDeadlines))
    <div class="sboard-deadlines" aria-label="Submission deadlines">
        <span class="sboard-deadlines__label"><i class="fas fa-calendar-check" aria-hidden="true"></i> Deadlines @include('partials.ui.help', ['key' => 'deadlines'])</span>
        @foreach($deadlineItems as $item)
            @php $due = $deadlines->get($item)?->due_at; @endphp
            <span class="sboard-deadline {{ $due && $due->isPast() ? "is-past" : "" }} {{ $due ? "" : "is-unset" }}">
                <b>{{ $deadlineShort[$item] }}</b> {{ $due ? $due->format("M j, g:i A") : "Not set" }}
            </span>
        @endforeach
        @if($canSetDeadlines)
        <details class="sboard-deadlines__edit">
            <summary class="btn btn-secondary btn-sm"><i class="fas fa-pen" aria-hidden="true"></i> Set deadlines</summary>
            <form method="POST" action="{{ route("submission-deadlines.update") }}" class="sboard-deadlines__form">
                @csrf
                <input type="hidden" name="school_year_id" value="{{ $board["schoolYear"]->id }}">
                <input type="hidden" name="semester" value="{{ $board["termCode"] }}">
                <input type="hidden" name="tab" value="{{ $board["tab"] }}">
                @foreach($deadlineItems as $item)
                <label class="sboard-deadlines__field">
                    <span>{{ \App\Services\SubmissionDeadlineService::ITEMS[$item] }}</span>
                    <input type="datetime-local" name="due[{{ $item }}]" class="form-control" value="{{ $deadlines->get($item)?->due_at?->format("Y-m-d\TH:i") }}">
                </label>
                @endforeach
                <p class="sboard-deadlines__hint">Leave a date blank to remove it. Faculty with a finalized teaching load for {{ $boardService->semesterLabel($semester) }} who have not submitted get an in-app and email reminder 3 days and 1 day before; the Dean office gets a summary after the deadline.</p>
                <button type="submit" class="btn btn-primary btn-sm">Save deadlines</button>
            </form>
        </details>
        @endif
    </div>
    @endif

    @if($isEq)
    <nav class="sboard-terms" role="tablist" aria-label="Exam term">
        @foreach($terms as $slug => $label)
        <button type="button" role="tab" class="sboard-terms__tab" data-term-tab="{{ $slug }}" aria-selected="{{ $slug === $defaultTerm ? 'true' : 'false' }}">
            <span class="sboard-terms__name">{{ $label }}</span>
            <span class="sboard-terms__count" data-term-count="{{ $slug }}"></span>
        </button>
        @endforeach
    </nav>
    @else
    <p class="sboard-terms sboard-terms--single"><span class="sboard-terms__name">Whole semester</span> <span class="sboard-terms__count" data-term-count="">&nbsp;</span></p>
    @endif

    @if(!$semester)
        <p class="sboard__empty">No semester folders for the active school year yet.</p>
    @elseif(empty($board['rows']))
        <p class="sboard__empty">No courses are available for you in this semester. Ask your Program Coordinator to assign courses.</p>
    @else
    <div class="sboard__scroll">
        <table class="sboard__table">
            <thead>
                <tr>
                    <th class="sboard__course" scope="col">Course</th>
                    @foreach($kinds as $kind => $kindLabel)<th scope="col" class="sboard__slot-head">{{ $kindHeaders[$kind] }}</th>@endforeach
                </tr>
            </thead>
            <tbody>
                @foreach($board['rows'] as $row)
                <tr data-board-row data-search="{{ strtolower($row['code'].' '.$row['title']) }}" data-mine="{{ $row['mine'] ? '1' : '0' }}" data-filled="{{ collect($row['cells'])->sum('count') > 0 ? '1' : '0' }}">
                    <th scope="row" class="sboard__course"><b>{{ $row['code'] }}</b><small>{{ $row['title'] }}</small></th>
                    @foreach($row['cells'] as $cell)
                    @php
                        $where = collect([$cell['term'] ? $terms[$cell['term']] : null, strtoupper($cell['kind'])])->filter()->implode(' ');
                        $cellDue = $deadlines->get($cell['term'] ?: $cell['kind'])?->due_at;
                        $isLate = $cellDue && $cell['firstAt'] && $cell['firstAt']->gt($cellDue);
                        $isMissing = $cellDue && $cell['count'] === 0 && $cellDue->isPast();
                    @endphp
                    <td class="sboard__slot" data-term="{{ $cell['term'] }}" data-slot-filled="{{ $cell['count'] > 0 ? '1' : '0' }}">
                        @if($cell['count'] > 0)
                            <button type="button" class="sboard-slot" data-board-cell="{{ $cell['id'] }}"
                                    aria-label="{{ $row['code'] }} {{ $where }}: {{ $stateLabels[$cell['state']] ?? '' }}, {{ $cell['latest'] }}{{ $cell['open'] ? ', '.$cell['open'].' open notes' : '' }}. Open files">
                                <span class="sboard-pill sboard-pill--{{ $cell['state'] }}">{{ $stateLabels[$cell['state']] ?? '' }}@if($cell['open']) · {{ $cell['open'] }}@endif</span>
                                <span class="sboard-slot__meta">{{ $cell['latest'] }}</span>
                                @if($cell['count'] > 1)<span class="sboard-slot__more">+{{ $cell['count'] - 1 }} more</span>@endif
                                @if($isLate)<span class="sboard-slot__late" title="First file uploaded after the {{ $cellDue->format('M j, g:i A') }} deadline">Late</span>@endif
                            </button>
                        @elseif($canUpload)
                            <button type="button" class="sboard-slot sboard-slot--empty" data-board-upload
                                    data-folder-id="{{ $cell['folderId'] }}" data-semester="{{ $semester->folder_id }}" data-subject="{{ $row['label'] }}"
                                    data-term="{{ $cell['term'] }}" data-kind="{{ $cell['kind'] }}"
                                    aria-label="Add {{ $where }} file for {{ $row['code'] }}">
                                <span class="sboard-slot__add"><i class="fas fa-plus" aria-hidden="true"></i> Add file</span>
                                @if($isMissing)<span class="sboard-slot__missing">Missing</span>@endif
                            </button>
                        @else
                            <span class="sboard-slot sboard-slot--empty sboard-slot--static">@if($isMissing)<span class="sboard-slot__missing">Missing</span>@else No file yet @endif</span>
                        @endif
                    </td>
                    @endforeach
                </tr>
                @endforeach
                <tr class="sboard__nomatch" data-board-nomatch hidden><td colspan="99">No courses match your search.</td></tr>
            </tbody>
        </table>
    </div>
    @endif

    <div class="sboard__legend" aria-label="Legend">
        @foreach(['submitted', 'viewed', 'needs_revision', 'revised', 'approved'] as $state)
            <span class="sboard-pill sboard-pill--{{ $state }}">{{ $state === 'approved' ? 'Approved (earlier)' : $stateLabels[$state] }}</span>
        @endforeach
        <span class="sboard__legend-hint">Click a file box to see its files{{ $canUpload ? ' · Add file uploads into that exact folder' : '' }}</span>
    </div>
    </div>
</section>

{{-- Side panel --}}
<div class="sboard-drawer-backdrop" data-board-backdrop hidden></div>
<aside class="sboard-drawer" id="submissionBoardDrawer" role="dialog" aria-modal="false" aria-labelledby="sboardDrawerTitle" hidden>
    <header class="sboard-drawer__head">
        <div>
            <p class="sboard-drawer__path" data-drawer-path></p>
            <h3 id="sboardDrawerTitle" data-drawer-title></h3>
        </div>
        <button type="button" class="sboard-drawer__close" data-drawer-close aria-label="Close panel"><i class="fas fa-times" aria-hidden="true"></i></button>
    </header>
    <div class="sboard-drawer__body" data-drawer-body></div>
    <footer class="sboard-drawer__foot" data-drawer-foot></footer>
</aside>

<script type="application/json" id="submissionBoardData">@json($cellData)</script>
@include('partials.submission-note-modal')

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', () => {
    const board = document.querySelector('[data-submission-board]');
    if (!board) return;
    const cells = JSON.parse(document.getElementById('submissionBoardData').textContent || '{}');
    const drawer = document.getElementById('submissionBoardDrawer');
    const backdrop = document.querySelector('[data-board-backdrop]');
    // Escape the workspace stacking context so the sticky page header can't cover the panel.
    document.body.append(backdrop, drawer);
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const boardUrl = board.dataset.boardUrl;
    let activeButton = null;

    const el = (tag, className, text) => { const node = document.createElement(tag); if (className) node.className = className; if (text !== undefined) node.textContent = text; return node; };
    const link = (label, href, className) => { const a = el('a', className, label); a.href = href; return a; };
    const postForm = (action, label, className, extra) => {
        const form = el('form'); form.method = 'POST'; form.action = action; form.className = 'sboard-inline-form';
        const token = el('input'); token.type = 'hidden'; token.name = '_token'; token.value = csrf; form.append(token);
        if (extra) extra(form);
        const submit = el('button', className, label); submit.type = 'submit'; form.append(submit);
        return form;
    };

    // Filters: course search + "my courses / with files".
    const search = board.querySelector('[data-board-search]');
    const mine = board.querySelector('[data-board-mine]');
    const isFaculty = @json(auth()->user()->isFaculty());
    function filterRows() {
        const query = (search?.value || '').trim().toLowerCase();
        let shown = 0;
        board.querySelectorAll('[data-board-row]').forEach(row => {
            const ok = (!query || row.dataset.search.includes(query)) && (!mine?.checked || row.dataset[isFaculty ? 'mine' : 'filled'] === '1');
            row.hidden = !ok; shown += ok ? 1 : 0;
        });
        const empty = board.querySelector('[data-board-nomatch]'); if (empty) empty.hidden = shown > 0;
        updateCounts();
    }
    // "x of y submitted" per term (or for the whole semester) follows the visible rows.
    function updateCounts() {
        board.querySelectorAll('[data-term-count]').forEach(label => {
            const term = label.dataset.termCount;
            const slots = [...board.querySelectorAll('[data-board-row]:not([hidden]) .sboard__slot')].filter(slot => (slot.dataset.term || '') === term);
            const filled = slots.filter(slot => slot.dataset.slotFilled === '1').length;
            label.textContent = filled + ' of ' + slots.length + ' submitted';
        });
    }
    search?.addEventListener('input', filterRows);
    mine?.addEventListener('change', filterRows);

    // Term tabs (Exam Questionnaires): switch instantly and remember the last one.
    const termKey = 'sboard-term-' + @json(auth()->id());
    function setTerm(term, focus = false) {
        const tab = board.querySelector('[data-term-tab="' + term + '"]');
        if (!tab) return;
        board.dataset.activeTerm = term;
        board.querySelectorAll('[data-term-tab]').forEach(item => {
            const on = item === tab;
            item.setAttribute('aria-selected', String(on)); item.tabIndex = on ? 0 : -1;
        });
        if (focus) tab.focus();
        try { localStorage.setItem(termKey, term); } catch (_) {}
    }
    const tabs = [...board.querySelectorAll('[data-term-tab]')];
    tabs.forEach((tab, index) => {
        tab.addEventListener('click', () => setTerm(tab.dataset.termTab));
        tab.addEventListener('keydown', event => {
            const step = event.key === 'ArrowRight' ? 1 : event.key === 'ArrowLeft' ? -1 : 0;
            if (step) { event.preventDefault(); setTerm(tabs[(index + step + tabs.length) % tabs.length].dataset.termTab, true); }
        });
    });
    if (tabs.length) {
        let saved = null; try { saved = localStorage.getItem(termKey); } catch (_) {}
        // A term from an old folder link wins over the remembered term.
        const wanted = board.dataset.focusTerm || saved;
        setTerm(wanted && board.querySelector('[data-term-tab="' + wanted + '"]') ? wanted : tabs[0].dataset.termTab);
    }
    updateCounts();

    function renderFile(file) {
        const card = el('article', 'sboard-file');
        card.append(el('h4', 'sboard-file__title', file.title));
        card.append(el('p', 'sboard-file__meta', file.meta));
        if (file.request) card.append(el('p', 'sboard-file__request', file.request));
        if (file.status) card.append(el('span', 'sboard-pill sboard-pill--' + file.status.tone, file.status.label));
        const actions = el('div', 'sboard-file__actions');
        actions.append(link('View', file.viewUrl, 'btn btn-primary btn-sm'));
        actions.append(link('Download', file.downloadUrl, 'btn btn-secondary btn-sm'));
        let versionList = null;
        if (file.versions.length) {
            const toggle = el('button', 'btn btn-secondary btn-sm', 'Versions (' + file.versions.length + ')'); toggle.type = 'button';
            toggle.setAttribute('aria-expanded', 'false');
            toggle.addEventListener('click', () => { versionList.hidden = !versionList.hidden; toggle.setAttribute('aria-expanded', String(!versionList.hidden)); });
            actions.append(toggle);
        }
        if (file.note) {
            const note = el('button', 'btn btn-sm submission-note-btn'); note.type = 'button';
            note.innerHTML = '<i class="fas fa-comment-dots" aria-hidden="true"></i> ';
            note.append('Leave note');
            note.dataset.openNoteModal = ''; note.dataset.noteUrl = file.note.url; note.dataset.noteTitle = file.note.title; note.dataset.noteVersion = file.note.version;
            actions.append(note);
        }
        card.append(actions);
        if (file.versions.length) {
            versionList = el('ul', 'sboard-versions'); versionList.hidden = true;
            file.versions.forEach(version => {
                const item = el('li'); item.append(el('span', '', version.label), link('View', version.viewUrl), link('Download', version.downloadUrl));
                versionList.append(item);
            });
            card.append(versionList);
        }
        if (file.revise) {
            const form = postForm(file.revise.url, 'Upload revised version', 'btn btn-primary btn-sm', form => {
                form.enctype = 'multipart/form-data';
                const label = el('label', 'sboard-revise__label', 'Revised file'); const input = el('input'); input.type = 'file'; input.name = 'file'; input.required = true; input.accept = file.revise.accept;
                label.append(input); form.append(label);
            });
            form.classList.add('sboard-revise'); form.hidden = true; form.dataset.reviseFor = file.id;
            card.append(form);
        }
        if (file.comments.length || file.views.length) {
            const notes = el('section', 'sboard-notes');
            notes.append(el('h5', '', 'Revision notes'));
            file.comments.forEach(comment => {
                const item = el('div', 'sboard-note' + (comment.open ? ' is-open' : ''));
                const body = el('p');
                if (comment.location) body.append(el('strong', '', comment.location), ' — ');
                body.append(comment.body);
                item.append(body, el('small', '', comment.meta));
                if (comment.addressUrl) item.append(postForm(comment.addressUrl, 'Mark addressed', 'btn btn-secondary btn-xs'));
                notes.append(item);
            });
            if (!file.comments.length) notes.append(el('p', 'sboard-notes__none', 'No revision notes yet.'));
            file.views.forEach(view => { const item = el('div', 'sboard-note sboard-note--view'); item.append(el('p', '', view.label), el('small', '', view.meta)); notes.append(item); });
            card.append(notes);
        }
        return card;
    }

    function openDrawer(id, button) {
        const cell = cells[id]; if (!cell) return;
        activeButton?.classList.remove('is-focused');
        activeButton = button; button.classList.add('is-focused');
        board.querySelectorAll('[data-board-row].is-selected').forEach(row => row.classList.remove('is-selected'));
        button.closest('[data-board-row]')?.classList.add('is-selected');
        drawer.querySelector('[data-drawer-path]').textContent = cell.path;
        drawer.querySelector('[data-drawer-title]').textContent = cell.title;
        const body = drawer.querySelector('[data-drawer-body]'); body.replaceChildren(...cell.files.map(renderFile));
        const foot = drawer.querySelector('[data-drawer-foot]'); foot.replaceChildren();
        const revisable = cell.files.filter(file => file.revise);
        if (revisable.length) {
            const revise = el('button', 'btn btn-primary', 'Upload revised version'); revise.type = 'button';
            revise.addEventListener('click', () => {
                const forms = body.querySelectorAll('.sboard-revise'); forms.forEach(form => { form.hidden = false; });
                forms[0]?.querySelector('input[type="file"]')?.focus();
            });
            foot.append(revise);
        }
        @if($canUpload)
        if (cell.folderId) {
            const add = el('button', 'btn btn-secondary', '+ Add file'); add.type = 'button';
            add.addEventListener('click', () => { closeDrawer(); window.openDocumentUploadAt?.(cell.folderId, {returnUrl: boardUrl, opener: button}); });
            foot.append(add);
        }
        @endif
        drawer.hidden = false; backdrop.hidden = false; document.body.classList.add('sboard-drawer-open');
        drawer.querySelector('[data-drawer-close]').focus();
    }
    function closeDrawer() {
        drawer.hidden = true; backdrop.hidden = true; document.body.classList.remove('sboard-drawer-open');
        board.querySelectorAll('[data-board-row].is-selected').forEach(row => row.classList.remove('is-selected'));
        activeButton?.classList.remove('is-focused'); activeButton?.focus();
    }
    drawer.querySelector('[data-drawer-close]').addEventListener('click', closeDrawer);
    backdrop.addEventListener('click', closeDrawer);
    document.addEventListener('keydown', event => { if (event.key === 'Escape' && !drawer.hidden && !document.querySelector('dialog[open]')) closeDrawer(); });

    // Revision banner: cycle open notes; "Upload revised version" jumps to the term and opens the file's panel.
    const bannerData = JSON.parse(document.getElementById('submissionBoardBanner')?.textContent || '[]');
    const banner = board.querySelector('[data-board-banner]');
    let bannerIndex = 0;
    function renderBanner() {
        const item = bannerData[bannerIndex];
        banner.querySelector('[data-banner-where]').textContent = item.where;
        const note = banner.querySelector('[data-banner-note]'); note.replaceChildren();
        if (item.location) note.append(el('strong', '', item.location + ': '));
        note.append(item.body + ' ', el('span', 'sboard-banner__by', '(' + item.by + ')'));
        const count = banner.querySelector('[data-banner-count]'); if (count) count.textContent = (bannerIndex + 1) + ' of ' + bannerData.length;
    }
    banner?.querySelector('[data-banner-next]')?.addEventListener('click', () => { bannerIndex = (bannerIndex + 1) % bannerData.length; renderBanner(); });
    banner?.querySelector('[data-banner-revise]')?.addEventListener('click', () => {
        const item = bannerData[bannerIndex];
        if (item.term) setTerm(item.term);
        const button = board.querySelector('[data-board-cell="' + item.cell + '"]');
        if (!button) return;
        const row = button.closest('[data-board-row]'); if (row?.hidden) { if (search) search.value = ''; if (mine) mine.checked = false; filterRows(); }
        openDrawer(item.cell, button);
        const forms = drawer.querySelectorAll('.sboard-revise'); forms.forEach(form => { form.hidden = false; });
        forms[0]?.querySelector('input[type="file"]')?.focus();
    });

    // Old folder links: open that leaf's files, or point at its empty "+ Add file" box.
    const focusFolder = parseInt(board.dataset.focusFolder, 10);
    if (focusFolder) {
        const cellId = Object.keys(cells).find(id => cells[id].folderId === focusFolder);
        const target = cellId ? board.querySelector('[data-board-cell="' + cellId + '"]') : board.querySelector('[data-board-upload][data-folder-id="' + focusFolder + '"]');
        if (target) {
            target.closest('[data-board-row]')?.classList.add('is-selected');
            target.scrollIntoView({block: 'center'});
            cellId ? openDrawer(cellId, target) : target.focus();
        }
    }

    board.addEventListener('click', async event => {
        const filled = event.target.closest('[data-board-cell]');
        if (filled) { openDrawer(filled.dataset.boardCell, filled); return; }
        const empty = event.target.closest('[data-board-upload]');
        if (!empty || empty.disabled) return;
        let folderId = parseInt(empty.dataset.folderId, 10) || null;
        if (!folderId) {
            // Course folders are created on first upload, exactly like the guided upload picker does.
            empty.disabled = true;
            try {
                const response = await fetch(board.dataset.slotUrl, {method: 'POST', headers: {'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf},
                    body: JSON.stringify({folder: empty.dataset.semester, subject: empty.dataset.subject, term: empty.dataset.term || null, kind: empty.dataset.kind})});
                if (!response.ok) throw new Error();
                folderId = (await response.json()).id; empty.dataset.folderId = folderId;
            } catch (_) {
                window.Swal ? Swal.fire({icon: 'error', title: 'Unable to open this course', text: 'Please try again, or use Upload Document at the top.'}) : alert('Unable to open this course. Please try again.');
                return;
            } finally { empty.disabled = false; }
        }
        window.openDocumentUploadAt?.(folderId, {returnUrl: boardUrl, opener: empty});
    });
});
</script>
@endpush
