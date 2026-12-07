<div class="theme-control">
    <div class="theme-seg" role="group" aria-label="Mod paparan">
        <button type="button" data-theme-mode="light" aria-pressed="false">Terang</button>
        <button type="button" data-theme-mode="dark" aria-pressed="false">Gelap</button>
        <button type="button" data-theme-mode="system" aria-pressed="false">Sistem</button>
    </div>
    @if ($showSidebarFinish ?? false)
        <button type="button" class="button button-secondary button-small sidebar-finish-control" data-sidebar-finish-toggle aria-pressed="false" aria-controls="sidebar" aria-label="Kaca pada menu sisi" title="Kaca pada menu sisi">Kaca</button>
    @endif
    <button type="button" class="icon-button motion-control" data-motion-toggle aria-pressed="false" aria-label="Kurangkan gerakan" title="Kurangkan gerakan"><x-icon name="accessibility" /></button>
</div>
