<script>
    window.addEventListener('pageshow', ({ persisted }) => {
        if (persisted) {
            window.location.reload();
        }
    });


    document.addEventListener('livewire:init', () => {
        Livewire.interceptRequest(({ onError }) => {
            onError(({ response, preventDefault }) => {
                if (response.status !== 409 || response.headers.get('X-Financial-Selection-Changed') !== '1') {
                    return;
                }

                preventDefault();

                if (window.confirm(@js(\App\Filament\Support\FinancialAccountSelection::RELOAD))) {
                    window.location.reload();
                }
            });
        });
    }, { once: true });
</script>
