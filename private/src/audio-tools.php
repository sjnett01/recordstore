<?php
declare(strict_types=1);
function recordstore_audio_binary(string $name, string $custom=''): string {
    $candidates=[]; if($custom!=='') $candidates[]=$custom;
    if(function_exists('exec')) { $out=[];$rc=1; @exec((stripos(PHP_OS_FAMILY,'Windows')===0?'where.exe':'command -v').' '.escapeshellarg($name).' 2>&1',$out,$rc); if($rc===0&&$out) $candidates[]=trim((string)$out[0]); }
    $paths=stripos(PHP_OS_FAMILY,'Windows')===0?['C:\\\\ffmpeg\\\\bin\\\\'.$name.'.exe','C:\\\\Tools\\\\ffmpeg\\\\bin\\\\'.$name.'.exe']:['/usr/bin/'.$name,'/usr/local/bin/'.$name,'/opt/bin/'.$name,'/opt/ffmpeg/bin/'.$name];
    foreach($paths as $path) $candidates[]=$path;
    foreach($candidates as $path) if($path!==''&&is_file($path)&&is_executable($path)) return $path; return '';
}
function recordstore_probe_audio_tools(string $ffmpeg, string $ffprobe): array {
    $ffmpeg=recordstore_audio_binary('ffmpeg',$ffmpeg); $ffprobe=recordstore_audio_binary('ffprobe',$ffprobe);
    $result=['ffmpeg'=>'','ffprobe'=>'','errors'=>[],'paths'=>['ffmpeg'=>$ffmpeg,'ffprobe'=>$ffprobe],'tested'=>[]];
    if(!function_exists('exec')) { $result['errors'][]='PHP exec() is disabled; automatic audio processing cannot be tested.'; return $result; }
    $dummy=sys_get_temp_dir().DIRECTORY_SEPARATOR.'recordstore-audio-test-'.bin2hex(random_bytes(6)).'.wav'; $pcm=str_repeat("\0",8000); $wav='RIFF'.pack('V',36+strlen($pcm)).'WAVEfmt '.pack('VvvVVvv',16,1,1,8000,16000,2,16).'data'.pack('V',strlen($pcm)).$pcm;
    if(@file_put_contents($dummy,$wav)===false) { $result['errors'][]='PHP could not create its temporary audio test file.'; return $result; }
    try {
        foreach ($result['paths'] as $key=>$bin) {
            $name=$key==='ffmpeg'?'FFmpeg':'FFprobe';
            if($bin==='') { $result['errors'][]=$name.' was not detected.'; continue; }
            $args=$key==='ffmpeg'?'-hide_banner -loglevel error -i '.escapeshellarg($dummy).' -f null -':'-v error -show_entries format=duration -of default=nw=1:nk=1 '.escapeshellarg($dummy);
            $out=[];$rc=1;
            @exec(escapeshellarg($bin).' '.$args.' 2>&1',$out,$rc);
            $result['tested'][$key]=true;
            if($rc===0)$result[$key]=$bin;
            else $result['errors'][]=$name.' was found at '.$bin.' but failed the audio test.';
        }
    } finally {
        @unlink($dummy);
    }
    return $result;
}
