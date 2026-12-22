const toggle = (id, cls, invert) => document.getElementById(id)?.addEventListener('change', e => {
    document.body.classList.toggle(cls, invert ? !e.target.checked : e.target.checked);
});
toggle('chkRuleDetails', 'hide-rule-details', true);
toggle('chkShowLores', 'hide-lores', true);
toggle('chkCompact', 'compact-mode', false);
document.getElementById('btnPrintNow')?.addEventListener('click', () => window.print());
document.getElementById('btnClosePrint')?.addEventListener('click', () => window.close());
