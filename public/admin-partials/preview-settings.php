<?php
$automaticPreviews = ($config['app']['preview_mode'] ?? 'auto') === 'auto';
$validatedTools = $automaticPreviews && ($previewSettings['mode'] ?? '') === 'auto'
    && !empty($previewSettings['ffmpeg']) && !empty($previewSettings['ffprobe']);
?>
<div class="section-title"><h1>Preview Settings</h1></div>
<form method="post" class="panel admin-compact-form cols" data-no-async>
    <p class="wide muted">Choose how new previews are made. Changing this setting leaves existing previews as they are.</p>
    <label class="wide">Preview generation
        <select name="preview_mode">
            <option value="manual" <?=($config['app']['preview_mode']??'auto')==='manual'?'selected':''?>>Manual preview upload</option>
            <option value="auto" <?=($config['app']['preview_mode']??'auto')!=='manual'?'selected':''?>>Automatic (FFmpeg / FFprobe)</option>
        </select>
        <small>Automatic mode is saved only after both tools pass an audio test. If they aren't available, ask your host to install them.</small>
    </label>
    <?php if (isset($previewToolTest)): ?>
        <div class="wide" role="status" aria-label="Audio tool test results">
            <strong><?= $previewToolTest['ffmpeg'] && $previewToolTest['ffprobe'] ? 'Detection successful' : 'Detection did not pass' ?></strong>
            <dl>
                <?php foreach (['ffmpeg'=>'FFmpeg','ffprobe'=>'FFprobe'] as $key=>$name):
                    $path=$previewToolTest['paths'][$key];
                    $status=$previewToolTest[$key] ? 'Passed' : ($path==='' ? 'Not found' : (empty($previewToolTest['tested'][$key]) ? 'Not tested' : 'Failed'));
                ?>
                    <dt><?=e($name)?> — <?=e($status)?></dt>
                    <dd><code><?=e($path ?: 'No executable detected')?></code></dd>
                <?php endforeach; ?>
            </dl>
            <?php if ($previewToolTest['errors']): ?><p><?=e(implode(' ', $previewToolTest['errors']))?></p><?php endif; ?>
            <small>No settings were saved. The preview mode is unchanged.</small>
        </div>
    <?php elseif ($automaticPreviews): ?>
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
    <input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
    <div class="wide form-actions">
        <button class="button" name="action" value="preview_settings_save">Save Preview Settings</button>
        <button class="button secondary" name="action" value="preview_settings_test">Test FFmpeg Detection</button>
    </div>
</form>
