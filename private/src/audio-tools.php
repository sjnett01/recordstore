<?php
declare(strict_types=1);
function recordstore_audio_binary(string $name, string $custom=''): string {
    if($custom!=='') return $custom;
    $windows=PHP_OS_FAMILY==='Windows';
    $filename=$name.($windows?'.exe':'');
    $directories=array_merge(explode(PATH_SEPARATOR,(string)getenv('PATH')),
        $windows?['C:/ffmpeg/bin','C:/Tools/ffmpeg/bin']:['/usr/bin','/usr/local/bin','/opt/bin','/opt/ffmpeg/bin']);
    $visible='';
    foreach(array_unique($directories) as $dir){
        if($dir==='' || ($dir[0]!=='/' && !($windows && preg_match('~^[A-Za-z]:[/\\\\\\\\]~',$dir)))) continue;
        $path=rtrim($dir,"/\\").DIRECTORY_SEPARATOR.$filename;
        if(!@is_file($path)) continue;
        if(@is_executable($path)) return $path;
        if($visible==='') $visible=$path;
    }
    return $visible;
}

function recordstore_audio_launch_error(int $code, array $output): string {
    $error=implode("\n",$output);
    if(preg_match('/shared libraries|DLL.*(?:missing|not found)|error while loading|bad interpreter/i',$error))
        return 'A required loader or library appears to be unavailable. Ask the host to check dependencies inside the PHP jail.';
    if(preg_match('/permission denied|operation not permitted|access is denied/i',$error))
        return 'The host denied execution. Ask about the PHP worker permissions, noexec mounts or hosting security policy.';
    if($code===127 || preg_match('/not found|no such file/i',$error))
        return 'The executable, shell or loader could not be started. Ask the host to check what is available inside the PHP jail.';
    if($code===126 || preg_match('/exec format|cannot execute|not a valid win32/i',$error))
        return 'The host could not execute this file. Check the binary format, architecture and execution policy.';
    return 'The executable failed its version check. Ask the host whether its PHP worker may run the installed tool.';
}
function recordstore_probe_audio_tools(string $ffmpeg, string $ffprobe): array {
    $ffmpeg=recordstore_audio_binary('ffmpeg',$ffmpeg); $ffprobe=recordstore_audio_binary('ffprobe',$ffprobe);
    $result=['ffmpeg'=>'','ffprobe'=>'','errors'=>[],'paths'=>['ffmpeg'=>$ffmpeg,'ffprobe'=>$ffprobe],'tested'=>[],'checks'=>[],'verified_preview'=>false];
    if(!function_exists('exec')) { $result['errors'][]='PHP exec() is disabled; automatic audio processing cannot be tested.'; return $result; }
    $dummy=sys_get_temp_dir().DIRECTORY_SEPARATOR.'recordstore-audio-test-'.bin2hex(random_bytes(6)).'.wav'; $pcm=str_repeat("\0",8000); $wav='RIFF'.pack('V',36+strlen($pcm)).'WAVEfmt '.pack('VvvVVvv',16,1,1,8000,16000,2,16).'data'.pack('V',strlen($pcm)).$pcm;
    $preview=$dummy.'.m4a';
    try {
        if(@file_put_contents($dummy,$wav)!==strlen($wav)) { $result['errors'][]='PHP could not write its temporary test file. Ask the host to check temporary directory permissions, open_basedir and disk quota.'; return $result; }
        foreach ($result['paths'] as $key=>$bin) {
            $name=$key==='ffmpeg'?'FFmpeg':'FFprobe';
            if($bin==='') {
                $result['checks'][$key]='Not found';
                $result['errors'][]=$name.' was not found in the PHP worker’s PATH or standard locations. Ask your host for the path visible to PHP or use manual uploads.';
                continue;
            }
            if(!@is_file($bin) || !@is_executable($bin)){
                $result['checks'][$key]='Not accessible';
                $result['errors'][]=$name.' is not accessible or executable by PHP. Check the path, file permissions and any chroot or open_basedir restrictions.';
                continue;
            }
            $out=[];$rc=1;
            @exec(escapeshellarg($bin).' -version 2>&1',$out,$rc);
            if($rc!==0 || !str_starts_with(strtolower($out[0]??''),$key.' version ')){
                $result['checks'][$key]='Could not run';
                $result['tested'][$key]=true;
                $result['errors'][]=$name.' (exit '.$rc.'): '.recordstore_audio_launch_error($rc,$out);
                continue;
            }
            $checkPreview=$key==='ffprobe' && $result['ffmpeg']!=='';
            $args=$key==='ffmpeg'
                ?'-nostdin -hide_banner -loglevel error -i '.escapeshellarg($dummy).' -c:a aac -b:a 192k -ar 44100 -ac 2 -movflags +faststart '.escapeshellarg($preview)
                :'-v error -select_streams a:0 -show_entries stream=codec_name,sample_rate,channels,duration -of json '.escapeshellarg($checkPreview?$preview:$dummy);
            $out=[];$rc=1;
            @exec(escapeshellarg($bin).' '.$args.($key==='ffmpeg'?' 2>&1':''),$out,$rc);
            $result['tested'][$key]=true;
            if($key==='ffmpeg'){
                $passed=$rc===0 && is_file($preview) && filesize($preview)>0;
            }else{
                $info=json_decode(implode("\n",$out),true);
                $stream=$info['streams'][0]??[];
                $passed=$rc===0 && (float)($stream['duration']??0)>0
                    && ($stream['codec_name']??'')===($checkPreview?'aac':'pcm_s16le')
                    && (int)($stream['sample_rate']??0)===($checkPreview?44100:8000)
                    && (int)($stream['channels']??0)===($checkPreview?2:1);
                $result['verified_preview']=$checkPreview && $passed;
            }
            if($passed)$result[$key]=$bin;
            $result['checks'][$key]=$passed?'Passed':'Audio test failed';
            if(!$passed) $result['errors'][]=$name.' started (audio test exit '.$rc.') but failed to '.($key==='ffmpeg'?'encode a test M4A. Check AAC/M4A support and temporary output access.':($checkPreview?'verify the test M4A. Check that this build can read AAC/M4A files.':'read the test WAV.'));
        }
    } finally {
        @unlink($dummy);
        @unlink($preview);
    }
    return $result;
}
