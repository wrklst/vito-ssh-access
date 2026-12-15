<script>
    // Whatever takes access away asks first. The question is text of the page, never code.
    document.addEventListener('submit', (event) => {
        const question = event.target.dataset ? event.target.dataset.confirm : null;
        if (question && !window.confirm(question)) event.preventDefault();
    });
</script>
@if ($embed)
    <script>
        // "All servers" leaves the page of the one server in Vito, too.
        document.querySelector('[data-all-servers]')?.addEventListener('click', (event) => {
            if (window.parent === window) return;
            event.preventDefault();
            window.parent.postMessage('ssh-access:all', location.origin);
        });
    </script>
@endif
