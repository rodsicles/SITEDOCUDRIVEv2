{{-- Task details dialog, filled from the clicked title's data (resources/js/task-details.js). --}}
<dialog class="ui-dialog task-details-dialog" id="taskDetailsDialog" aria-labelledby="taskDetailsTitle">
    <header class="ui-dialog__head">
        <div>
            <p class="task-details__eyebrow">Task details</p>
            <h2 class="ui-dialog__title task-details__title" id="taskDetailsTitle"></h2>
        </div>
        <button type="button" class="ui-dialog__close" data-task-close aria-label="Close">&times;</button>
    </header>
    <div class="ui-dialog__body">
        <dl class="task-details__meta" data-task-meta></dl>
        <h3 class="task-details__label">Description</h3>
        <p class="task-details__description" data-task-description></p>
        <h3 class="task-details__label">Attachments</h3>
        <ul class="task-details__files" data-task-files></ul>
    </div>
    <footer class="ui-dialog__foot">
        <button type="button" class="btn btn-secondary" data-task-close>Close</button>
    </footer>
</dialog>
