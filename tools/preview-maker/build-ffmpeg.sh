#!/usr/bin/env bash
set -euo pipefail
# Run with Bash on Debian/Ubuntu with gcc, make, curl, xz-utils and gcc-mingw-w64-x86-64.
version=8.1.1
build=$(mktemp -d /tmp/recordstore-ffmpeg.XXXXXX)
echo "$build"
cd "$build"
curl -fLsS "https://ffmpeg.org/releases/ffmpeg-$version.tar.xz" -o "ffmpeg-$version.tar.xz"
echo "b6863adde98898f42602017462871b5f6333e65aec803fdd7a6308639c52edf3  ffmpeg-$version.tar.xz" | sha256sum -c -
tar xf "ffmpeg-$version.tar.xz"
cd "ffmpeg-$version"
./configure --target-os=mingw32 --arch=x86_64 --cross-prefix=x86_64-w64-mingw32- \
  --disable-x86asm --disable-doc --disable-ffplay --disable-network --disable-autodetect \
  --disable-pthreads --disable-everything --enable-small \
  --enable-protocol=file,pipe --enable-demuxer=wav,mp3,concat,mov \
  --enable-parser=mpegaudio,aac \
  --enable-decoder=mp3,aac,pcm_s16le,pcm_s24le,pcm_s32le,pcm_s64le,pcm_u8,pcm_f32le,pcm_f64le,pcm_alaw,pcm_mulaw \
  --enable-encoder=pcm_s16le,aac --enable-muxer=wav,ipod \
  --enable-filter=afade,loudnorm,sine,apad,aresample
make -j"${JOBS:-6}" > ../build.log 2>&1
ls -lh ffmpeg.exe ffprobe.exe
