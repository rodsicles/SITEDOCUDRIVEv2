/** "Who submitted" panel on Analytics: switch semester / term panes without reloading. */
document.querySelectorAll('[data-compliance-names]').forEach((panel) => {
    const state = {
        semester: panel.querySelector('[data-names-semester][aria-pressed="true"]')?.dataset.namesSemester,
        section: panel.querySelector('[data-names-section][aria-pressed="true"]')?.dataset.namesSection,
    };
    const render = () => {
        panel.querySelectorAll('[data-names-semester]').forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.namesSemester === state.semester)));
        panel.querySelectorAll('[data-names-section]').forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.namesSection === state.section)));
        panel.querySelectorAll('[data-names-pane]').forEach((pane) => {
            pane.hidden = pane.dataset.namesPane !== `${state.semester}|${state.section}`;
        });
    };
    panel.addEventListener('click', (event) => {
        const button = event.target.closest('button[data-names-semester], button[data-names-section]');
        if (!button) return;
        if (button.dataset.namesSemester) state.semester = button.dataset.namesSemester;
        if (button.dataset.namesSection) state.section = button.dataset.namesSection;
        render();
    });
});
