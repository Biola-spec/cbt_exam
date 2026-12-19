(() => {
    const rootId = 'school-report-print-root';

    function removePrintSheet() {
        document.getElementById(rootId)?.remove();
    }

    function preparePrintSheet() {
        removePrintSheet();
        const papers = Array.from(document.querySelectorAll('.term-report-page .report-paper'));
        const active = papers.filter(paper => paper.classList.contains('print-active'));
        const selected = active.length ? active : papers;
        const earlyReport = document.querySelector('.ey-mobile-report-stage .ey-report');
        if (!selected.length && !earlyReport) return;

        const root = document.createElement('div');
        root.id = rootId;
        if (selected.length) {
            const page = document.createElement('main');
            page.className = 'term-report-page';
            selected.forEach(paper => {
                const copy = paper.cloneNode(true);
                copy.classList.remove('print-active');
                copy.querySelectorAll('.no-print').forEach(element => element.remove());
                page.appendChild(copy);
            });
            root.appendChild(page);
        } else {
            root.appendChild(earlyReport.cloneNode(true));
        }
        document.body.appendChild(root);
    }

    window.addEventListener('beforeprint', preparePrintSheet);
    window.addEventListener('afterprint', removePrintSheet);
})();
