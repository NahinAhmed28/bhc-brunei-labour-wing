{{-- A page the browser kept in memory is hidden and reloaded on Back, so a token that moved on is never shown on its old page. --}}
@push('scripts')
<script>
window.addEventListener('pagehide', function (event) {
    if (event.persisted) {
        document.documentElement.style.visibility = 'hidden';
    }
});
window.addEventListener('pageshow', function (event) {
    if (event.persisted) {
        window.location.reload();
    }
});
</script>
@endpush
