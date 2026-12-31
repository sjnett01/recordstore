<?php
$automaticPreviews = ($config['app']['preview_mode'] ?? 'auto') === 'auto';
$validatedTools = $automaticPreviews && ($previewSettings['mode'] ?? '') === 'auto'
    && !empty($previewSettings['ffmpeg']) && !empty($previewSettings['ffprobe']);
?>
<div class="section-title"><h1>Preview Settings</h1></div>
<form method="post" class="panel admin-compact-form cols">
    <p class="wide muted">Choose how new previews are made. Changing this setting leaves existing previews as they are.</p>
    <label class="wide">Preview generation
        <select name="preview_mode">
            <option value="manual" <?=($config['app']['preview_mode']??'auto')==='manual'?'selected':''?>>Manual preview upload</option>
            <option value="auto" <?=($config['app']['preview_mode']??'auto')!=='manual'?'selected':''?>>Automatic (FFmpeg / FFprobe)</option>
        </select>
        <small>Automatic mode is saved only after both tools pass an audio test. If they aren't available, ask your host to install them.</small>
    </label>
    <?php if ($automaticPreviews): ?>
        <div class="wide" aria-label="Audio tool detection">
            <strong><?= $validatedTools ? 'Detection successful: FFmpeg and FFprobe passed the audio test on save.' : 'Configured audio tools' ?></strong>
            <dl>
                <dt>FFmpeg</dt>
                <dd><code><?=e(($config['app']['ffmpeg_path'] ?? '') ?: 'Not set')?></code></dd>
                <dt>FFprobe</dt>
                <dd><code><?=e(($config['app']['ffprobe_path'] ?? '') ?: 'Not set')?></code></dd>
            </dl>
            <?php if (!$validatedTools): ?><small>Save Automatic mode to run the detection test and confirm both paths.</small><?php endif; ?>
        </div>
    <?php endif; ?>
    <input type="hidden" name="action" value="preview_settings_save">
    <input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
    <div class="wide"><button class="button">Save Preview Settings</button></div>
</form>
