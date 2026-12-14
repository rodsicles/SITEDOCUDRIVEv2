{{-- "Share access" dialog (resources/js/document-actions.js). Filled from GET documents.share.show; saved with PUT documents.share.update. --}}
<dialog class="ui-dialog doc-share-dialog" id="docShareDialog" aria-labelledby="docShareTitle">
    <header class="ui-dialog__head">
        <div>
            <h2 class="ui-dialog__title" id="docShareTitle">Share access</h2>
            <p class="ui-dialog__subtitle" data-share-file></p>
        </div>
        <button type="button" class="ui-dialog__close" data-share-close aria-label="Close">&times;</button>
    </header>
    <div class="ui-dialog__body">
        <p class="doc-share__note">People you choose can <strong>view and download</strong> this file. They cannot edit, move or delete it.</p>
        <div class="doc-share__chips" role="group" aria-label="Program" data-share-programs></div>
        <div class="doc-share__tools">
            <label class="sr-only" for="docShareRole">Role</label>
            <select id="docShareRole" class="form-control" data-share-role>
                <option value="">All roles</option>
                <option value="Faculty">Faculty</option>
                <option value="Coordinator">Program Coordinators</option>
                <option value="Dean's Office">Dean's Office</option>
            </select>
            <label class="sr-only" for="docShareSearch">Search people</label>
            <input id="docShareSearch" type="search" class="form-control" placeholder="Search by name" data-share-search autocomplete="off">
        </div>
        <div class="doc-share__bulk">
            <button type="button" class="doc-share__link" data-share-select-all>Select all shown</button>
            <span aria-hidden="true">·</span>
            <button type="button" class="doc-share__link" data-share-clear-shown>Clear shown</button>
            <span class="doc-share__shown" data-share-shown></span>
        </div>
        <ul class="doc-share__people" data-share-people aria-label="People"></ul>
        <div class="doc-share__access">
            <p class="doc-share__access-title">People with access <span data-share-count>(0)</span></p>
            <ul class="doc-share__selected" data-share-selected></ul>
        </div>
        <p class="doc-share__error" role="alert" data-share-error hidden></p>
    </div>
    <footer class="ui-dialog__foot">
        <button type="button" class="btn btn-secondary" data-share-close>Cancel</button>
        <button type="button" class="btn btn-primary" data-share-save>Save access</button>
    </footer>
</dialog>
