<?php if (($config['app']['preview_mode'] ?? 'auto') === 'manual'): ?>
<div class="master-drop manual-preview-upload">
    <label>Manual preview upload
        <input type="file" name="preview" accept="audio/mpeg,audio/mp4,audio/aac,.mp3,.m4a,.aac,.wav" required>
    </label>
    <div><a class="preview-maker-download" href="<?=e(asset_url('assets/downloads/recordstore-preview-maker-windows-x64.zip'))?>" download>Download Preview Maker (Windows x64)</a></div>
    <small>Extract the ZIP, make a preview from your master, then upload the M4A here.</small>
</div>
<?php endif; ?>
