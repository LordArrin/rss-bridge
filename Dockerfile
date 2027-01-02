ARG ALPINE_VERSION=3.25

# RSS Bridge
ARG IMAGE_VERSION=1.3.7
ARG VERSION_PLACEHOLDER=__RSSBRIDGE_IMAGE_VERSION__

# Versions
ARG CURL_VERSION=2.5.0
ARG NGINX_VERSION=1.31.7
ARG OPENSSL_VERSION=4.1.1
ARG PCRE_VERSION=10.50
ARG MIMALLOC_VERSION=3.7.3
ARG ZLIB_NG_VERSION=2.4.0-rc2
ARG LIBEVENT_VERSION=2.2.2-alpha
ARG MEMCACHED_VERSION=1.6.47
ARG LIBMEMCACHED_VERSION=1.2.0
ARG S6_OVERLAY_VERSION=3.2.3.2
ARG BUSYBOX_VERSION=1.38.0

# PHP
ARG PHP_VERSION=8.6.1
ARG APCU_VERSION=5.2.0
ARG MSGPACK_VERSION=3.0.2
ARG ZSTD_EXT_VERSION=0.20.0
ARG BROTLI_EXT_VERSION=0.21.1
ARG MEMCACHED_EXT_VERSION=3.4.0
ARG COMPOSER_VERSION=2.11.4

# URLs
ARG BROTLI_URL=https://github.com/google/ngx_brotli.git
ARG HEADERS_MORE_URL=https://github.com/openresty/headers-more-nginx-module.git

# Architecture defaults
ARG X86_MARCH=x86-64
ARG X86_MTUNE=generic
ARG X86_CFI_FLAGS=""
ARG ARM_MARCH=armv8-a
ARG ARM_MTUNE=generic
ARG ARM_CFI_FLAGS="-mbranch-protection=standard"

# Build options
ARG BUILD_JOBS=0
ARG ENABLE_LTO=ON

FROM alpine:${ALPINE_VERSION} AS builder

ARG CURL_VERSION NGINX_VERSION OPENSSL_VERSION PCRE_VERSION MIMALLOC_VERSION
ARG ZLIB_NG_VERSION LIBEVENT_VERSION MEMCACHED_VERSION LIBMEMCACHED_VERSION BUSYBOX_VERSION
ARG PHP_VERSION APCU_VERSION MSGPACK_VERSION ZSTD_EXT_VERSION BROTLI_EXT_VERSION MEMCACHED_EXT_VERSION COMPOSER_VERSION
ARG BROTLI_URL HEADERS_MORE_URL
ARG X86_MARCH X86_MTUNE X86_CFI_FLAGS
ARG ARM_MARCH ARM_MTUNE ARM_CFI_FLAGS
ARG BUILD_JOBS ENABLE_LTO
ARG IMAGE_VERSION VERSION_PLACEHOLDER

SHELL ["/bin/ash", "-euo", "pipefail", "-c"]
WORKDIR /tmp

# Toolchain (flex/bison: libmemcached CSL parser generators)
RUN apk update && apk upgrade --no-cache && \
    apk add --no-cache \
        build-base linux-headers fortify-headers ccache \
        wget perl git mold cmake pkgconfig unzip flex bison

ENV CCACHE_DIR=/ccache \
    CCACHE_MAXSIZE=2G \
    PATH=/usr/lib/ccache:$PATH

# Shared compile flags -> /tmp/env.sh, sourced by every build step.
RUN <<'SCRIPT'
set -eu

if [ "$BUILD_JOBS" = "0" ]; then NB_PROC="$(nproc)"; else NB_PROC="$BUILD_JOBS"; fi
if [ "$ENABLE_LTO" = "ON" ]; then LTO_FLAG="-flto=auto"; else LTO_FLAG=""; fi

case "$(uname -m)" in
    x86_64)  MARCH="$X86_MARCH"; MTUNE="$X86_MTUNE"; CFI_FLAGS="$X86_CFI_FLAGS" ;;
    aarch64) MARCH="$ARM_MARCH"; MTUNE="$ARM_MTUNE"; CFI_FLAGS="$ARM_CFI_FLAGS" ;;
    *) echo "unsupported arch: $(uname -m)" >&2; exit 1 ;;
esac

HARDENING_CFLAGS="-fstack-protector-strong -fstack-clash-protection --param=ssp-buffer-size=4 \
-Wp,-U_FORTIFY_SOURCE,-D_FORTIFY_SOURCE=3 -Wformat -Werror=format-security ${CFI_FLAGS} \
-fno-plt -fno-semantic-interposition -ftrivial-auto-var-init=zero -fzero-call-used-regs=used-gpr \
-ftrapv -fno-delete-null-pointer-checks -fipa-pta -fno-math-errno -fomit-frame-pointer"

cat > /tmp/env.sh <<EOF
export NB_PROC='$NB_PROC'
export LTO_FLAG='$LTO_FLAG'
export MARCH='$MARCH' MTUNE='$MTUNE' CFI_FLAGS='$CFI_FLAGS'
export HARDENING_CFLAGS='$HARDENING_CFLAGS'
export OPT_CFLAGS='-O3 -march=$MARCH -mtune=$MTUNE -pipe -g1 -grecord-gcc-switches $LTO_FLAG $HARDENING_CFLAGS'
export OPT_LDFLAGS='-Wl,-z,relro -Wl,-z,now -Wl,-z,noexecstack -Wl,-z,defs -Wl,--build-id=sha1 -Wl,--as-needed $CFI_FLAGS $LTO_FLAG'
export CC='ccache gcc' CXX='ccache g++'
EOF

echo "build-env: $(uname -m) march=$MARCH mtune=$MTUNE jobs=$NB_PROC lto='$LTO_FLAG'"
SCRIPT

# =============================================================================
# Minimal BusyBox (static-PIE; applets: ash cat false kill mkdir rm true timeout)
#
# /bin/sh cannot be removed: s6-overlay's own scripts (/init, preinit, stage0,
# rc.init, printcontenv) are #!/bin/sh, and PHP exec() spawns /bin/sh -c for the
# bridge sandbox. This build keeps exactly the applets those paths need and
# compiles out everything else (nc, wget, tar, vi, dd, ...). true/false are
# required: s6 stage0 executes them as commands via shell variables.
#
# kconfig mechanics (verified against 1.38.0 sources):
# - allnoconfig ignores KCONFIG_ALLCONFIG for bool symbols: apply the fragment
#   by editing .config between allnoconfig and oldconfig.
# - CONFIG_PIE depends on !STATIC: static-PIE = CONFIG_STATIC=y + -fPIE in
#   EXTRA_CFLAGS + CFLAGS_busybox=-static-pie on the make command line (the
#   command-line override beats the makefile's += -static, and the flag reaches
#   only the final link, not the intermediate ld -r partial links).
# - CONFIG_BUSYBOX=y is required for the multiplexer name and --list.
# - -ftrapv is excluded here: ash evaluates user arithmetic $((...)) where
#   signed overflow is legitimate input; the rest of the hardening is intact.
# - The build auto-strips "busybox"; symbol gates run on busybox_unstripped.
# =============================================================================
RUN --mount=type=cache,target=/ccache <<'SCRIPT'
set -eu
. /tmp/env.sh

wget -O /tmp/busybox.tar.bz2 --tries=3 "https://busybox.net/downloads/busybox-${BUSYBOX_VERSION}.tar.bz2" || \
    wget -O /tmp/busybox.tar.bz2 --tries=3 "https://sources.buildroot.net/busybox/busybox-${BUSYBOX_VERSION}.tar.bz2"
tar xjf /tmp/busybox.tar.bz2 -C /tmp
cd "/tmp/busybox-${BUSYBOX_VERSION}"

cat > /tmp/busybox.fragment <<'EOF'
CONFIG_BUSYBOX=y
CONFIG_ASH=y
CONFIG_SH_IS_ASH=y
CONFIG_ASH_ECHO=y
CONFIG_ASH_PRINTF=y
CONFIG_ASH_TEST=y
CONFIG_FEATURE_SH_MATH=y
CONFIG_CAT=y
CONFIG_MKDIR=y
CONFIG_RM=y
CONFIG_KILL=y
CONFIG_TRUE=y
CONFIG_FALSE=y
CONFIG_TIMEOUT=y
CONFIG_STATIC=y
EOF

BB_HARDENING=$(printf '%s' "$HARDENING_CFLAGS" | sed 's/-ftrapv//g')
BB_CFLAGS="-O3 -march=$MARCH -mtune=$MTUNE -pipe $LTO_FLAG $BB_HARDENING -fPIE"
BB_LDFLAGS="-Wl,-z,relro -Wl,-z,now -Wl,-z,noexecstack -Wl,--build-id=sha1 $LTO_FLAG"

make allnoconfig
while IFS= read -r line; do
    sym="${line%%=*}"
    sed -i "s|^# ${sym} is not set$|${line}|" .config
done < /tmp/busybox.fragment
sed -i "s|^CONFIG_EXTRA_CFLAGS=.*|CONFIG_EXTRA_CFLAGS=\"${BB_CFLAGS}\"|" .config
sed -i "s|^CONFIG_EXTRA_LDFLAGS=.*|CONFIG_EXTRA_LDFLAGS=\"${BB_LDFLAGS}\"|" .config
make oldconfig < /dev/null

fail() { echo "BUSYBOX GATE FAILED: $*" >&2; exit 1; }

for sym in BUSYBOX ASH SH_IS_ASH ASH_ECHO ASH_PRINTF ASH_TEST FEATURE_SH_MATH CAT MKDIR RM KILL TRUE FALSE TIMEOUT STATIC; do
    grep -q "^CONFIG_${sym}=y$" .config || fail "CONFIG_${sym} not enabled"
done

make -j "$NB_PROC" CFLAGS_busybox="-static-pie"

# ========================= GATE 1/4: static-PIE ELF + hardening =========================
readelf -hW busybox_unstripped | grep 'DYN' >/dev/null || fail "static-PIE must be ET_DYN"
if readelf -lW busybox_unstripped | grep 'INTERP'; then fail "PT_INTERP present (not static)"; fi
if readelf -dW busybox_unstripped | grep 'NEEDED'; then fail "dynamic dependencies present"; fi
readelf -lW busybox_unstripped | grep 'GNU_RELRO' >/dev/null || fail "no GNU_RELRO"
readelf -dW busybox_unstripped | grep 'NOW' >/dev/null || fail "no BIND_NOW"
readelf -lW busybox_unstripped | grep 'GNU_STACK' >/dev/null || fail "no GNU_STACK"
if readelf -lW busybox_unstripped | grep 'GNU_STACK' | grep 'RWE'; then fail "executable stack"; fi
readelf -sW busybox_unstripped | grep '__stack_chk_fail' >/dev/null || fail "stack protector dropped"

# ========================= GATE 2/4: toolchain provenance (LTO/CFI) =========================
if [ -n "$LTO_FLAG" ]; then
    readelf -SW shell/ash.o | grep '\.gnu\.lto_' >/dev/null || fail "no LTO bytecode in ash.o"
fi
if [ -n "$CFI_FLAGS" ]; then
    case "$(uname -m)" in
        x86_64)
            readelf -n shell/ash.o | grep 'IBT' >/dev/null || fail "IBT missing in ash.o"
            readelf -n shell/ash.o | grep 'SHSTK' >/dev/null || fail "SHSTK missing in ash.o"
            ;;
        aarch64)
            readelf -n shell/ash.o | grep 'BTI' >/dev/null || fail "BTI missing in ash.o"
            readelf -n shell/ash.o | grep 'PAC' >/dev/null || fail "PAC missing in ash.o"
            ;;
    esac
fi

# ========================= GATE 3/4: exact applet whitelist =========================
./busybox --list | sort > /tmp/bb-actual
printf 'ash\ncat\nfalse\nkill\nmkdir\nrm\nsh\ntimeout\ntrue\n' > /tmp/bb-expected
cmp /tmp/bb-expected /tmp/bb-actual || { diff /tmp/bb-expected /tmp/bb-actual >&2 || true; fail "applet whitelist mismatch"; }

# ========================= GATE 4/4: functional smoke =========================
./busybox ash -c 'x=$((6*7)); test "$x" = 42'
./busybox ash -c 'echo probe | { read v; test "$v" = probe; }'
./busybox ash -c 'trap : INT; set -e; set -- a b c; while test "$#" -gt 0; do shift; done'
./busybox ash -c 'kill -0 $$'
./busybox ash -c 'true && ! false'
./busybox mkdir -p /tmp/bb-smoke/d
./busybox ash -c 'echo hi > /tmp/bb-smoke/d/f'
./busybox cat /tmp/bb-smoke/d/f | grep -q hi
./busybox rm -rf /tmp/bb-smoke
./busybox timeout 5 ./busybox ash -c 'exit 0'
rc=0; ./busybox timeout 5 ./busybox ash -c 'exit 7' || rc=$?
test "$rc" = 7 || fail "timeout does not propagate child exit code"
rc=0; ./busybox timeout 1 ./busybox ash -c 'while :; do :; done' || rc=$?
test "$rc" -ne 0 || fail "timeout did not kill a hung child"
echo "busybox gates: OK"

mkdir -p /busybox-mini
cp busybox /busybox-mini/busybox
rm -f /tmp/bb-actual /tmp/bb-expected /tmp/busybox.fragment
SCRIPT

# =============================================================================
# PCRE2 (static, PIC; shared by nginx and PHP via pkg-config)
# =============================================================================
RUN --mount=type=cache,target=/ccache <<'SCRIPT'
set -eu
. /tmp/env.sh

wget -O - --tries=3 "https://github.com/PCRE2Project/pcre2/releases/download/pcre2-${PCRE_VERSION}/pcre2-${PCRE_VERSION}.tar.gz" | tar xzf - -C /tmp
cd "/tmp/pcre2-${PCRE_VERSION}"
sed -i 's/set(CMAKE_C_VISIBILITY_PRESET hidden)/set(CMAKE_C_VISIBILITY_PRESET default)/' CMakeLists.txt
mkdir -p build && cd build
cmake \
    -DCMAKE_INSTALL_PREFIX=/usr/local/pcre2 \
    -DCMAKE_INSTALL_LIBDIR=lib \
    -DCMAKE_BUILD_TYPE=Release \
    -DBUILD_SHARED_LIBS=OFF \
    -DBUILD_STATIC_LIBS=ON \
    -DPCRE2_STATIC_PIC=ON \
    -DPCRE2_SUPPORT_JIT=ON \
    -DPCRE2_SUPPORT_UNICODE=ON \
    -DPCRE2_NEVER_BACKSLASH_C=ON \
    -DPCRE2_SUPPORT_LIBZ=OFF \
    -DPCRE2_SUPPORT_LIBBZ2=OFF \
    -DPCRE2_SUPPORT_LIBREADLINE=OFF \
    -DPCRE2_BUILD_PCRE2GREP=OFF \
    -DPCRE2_BUILD_TESTS=OFF \
    -DCMAKE_C_FLAGS="$OPT_CFLAGS" \
    -DCMAKE_EXE_LINKER_FLAGS="$OPT_LDFLAGS" \
    ..
make -j "$NB_PROC"
make install

# ========================= GATE: PCRE2 install artifacts =========================
fail() { echo "PCRE2 GATE FAILED: $*" >&2; exit 1; }
test -f /usr/local/pcre2/lib/libpcre2-8.a || fail "static archive missing"
test -f /usr/local/pcre2/lib/pkgconfig/libpcre2-8.pc || fail "pkg-config file missing (PHP discovers PCRE2 only via pkg-config)"
grep -q "Version: ${PCRE_VERSION}" /usr/local/pcre2/lib/pkgconfig/libpcre2-8.pc || fail "pkg-config version mismatch"
test -f /usr/local/pcre2/include/pcre2.h || fail "pcre2.h missing (needed for PHP installed headers)"
echo "pcre2 gates: OK"
SCRIPT

# =============================================================================
# zlib-ng (static, zlib-compatible; linked into nginx and PHP)
# =============================================================================
RUN --mount=type=cache,target=/ccache <<'SCRIPT'
set -eu
. /tmp/env.sh

git clone --depth 1 -b "${ZLIB_NG_VERSION}" https://github.com/zlib-ng/zlib-ng.git /tmp/zlib-ng
cd /tmp/zlib-ng
mkdir -p build && cd build
cmake \
    -DCMAKE_INSTALL_PREFIX=/usr/local/zlib-ng \
    -DZLIB_COMPAT=ON \
    -DBUILD_SHARED_LIBS=OFF \
    -DBUILD_TESTING=OFF \
    -DWITH_OPTIM=ON \
    -DWITH_NEW_STRATEGIES=ON \
    -DCMAKE_C_FLAGS="$OPT_CFLAGS -fPIC" \
    -DCMAKE_EXE_LINKER_FLAGS="$OPT_LDFLAGS" \
    ..
make -j "$NB_PROC"
make install
ln -sf /usr/local/zlib-ng/include/zlib.h /usr/include/zlib.h
ln -sf /usr/local/zlib-ng/include/zconf.h /usr/include/zconf.h

# ========================= GATE: zlib-ng install artifacts =========================
fail() { echo "ZLIB-NG GATE FAILED: $*" >&2; exit 1; }
test -f /usr/local/zlib-ng/lib/libz.a || fail "static archive missing"
test -f /usr/local/zlib-ng/include/zlib.h || fail "zlib.h missing"
echo "zlib-ng gates: OK"
SCRIPT

# =============================================================================
# Brotli static deps for ngx_brotli
# =============================================================================
RUN --mount=type=cache,target=/ccache <<'SCRIPT'
set -eu
. /tmp/env.sh

git clone --depth 1 "${BROTLI_URL}" /tmp/ngx_brotli
cd /tmp/ngx_brotli
git submodule update --init
cd /tmp/ngx_brotli/deps/brotli
mkdir -p out && cd out
cmake \
    -DCMAKE_BUILD_TYPE=Release \
    -DBUILD_SHARED_LIBS=OFF \
    -DCMAKE_C_FLAGS="$OPT_CFLAGS -fPIC" \
    -DCMAKE_CXX_FLAGS="$OPT_CFLAGS -fPIC" \
    -DCMAKE_EXE_LINKER_FLAGS="$OPT_LDFLAGS" \
    -DCMAKE_INSTALL_PREFIX=./installed \
    ..
cmake --build . --config Release --target brotlienc brotlidec brotlicommon --parallel "$NB_PROC"
make install
SCRIPT

# =============================================================================
# mimalloc (secure mode; LD_PRELOAD allocator for the runtime)
# =============================================================================
RUN --mount=type=cache,target=/ccache <<'SCRIPT'
set -eu
. /tmp/env.sh

git clone --depth 1 -b "v${MIMALLOC_VERSION}" https://github.com/microsoft/mimalloc.git /tmp/mimalloc
cd /tmp/mimalloc
mkdir -p out/release && cd out/release
cmake \
    -DCMAKE_BUILD_TYPE=Release \
    -DMI_SECURE=ON \
    -DMI_BUILD_SHARED=ON \
    -DMI_BUILD_STATIC=OFF \
    -DMI_BUILD_TESTS=OFF \
    -DMI_BUILD_OBJECT=OFF \
    -DMI_LIBC_MUSL=ON \
    -DCMAKE_INSTALL_PREFIX=/tmp/mimalloc-install \
    -DCMAKE_C_FLAGS="$OPT_CFLAGS -fPIC" \
    -DCMAKE_SHARED_LINKER_FLAGS="$OPT_LDFLAGS" \
    ../..
make -j "$NB_PROC"
make install
SCRIPT

# =============================================================================
# libevent (static; dependency of the memcached SERVER only)
# =============================================================================
RUN --mount=type=cache,target=/ccache <<'SCRIPT'
set -eu
. /tmp/env.sh

wget -O - --tries=3 "https://github.com/libevent/libevent/releases/download/release-${LIBEVENT_VERSION}/libevent-${LIBEVENT_VERSION}.tar.gz" | tar zxf - -C /tmp
cd "/tmp/libevent-${LIBEVENT_VERSION}"
./configure \
    --prefix=/usr/local/libevent \
    --disable-shared \
    --enable-static \
    --disable-openssl \
    --disable-samples \
    CFLAGS="$OPT_CFLAGS -fPIC" \
    LDFLAGS="$OPT_LDFLAGS"
make -j "$NB_PROC"
make install
SCRIPT

# =============================================================================
# memcached server (fully static)
# =============================================================================
RUN --mount=type=cache,target=/ccache <<'SCRIPT'
set -eu
. /tmp/env.sh

wget -O - --tries=3 "https://memcached.org/files/memcached-${MEMCACHED_VERSION}.tar.gz" | tar zxf - -C /tmp
cd "/tmp/memcached-${MEMCACHED_VERSION}"
./configure \
    --prefix=/usr/local/memcached \
    --disable-coverage \
    --enable-static \
    --disable-dependency-tracking \
    --with-libevent=/usr/local/libevent \
    CFLAGS="$OPT_CFLAGS" \
    LDFLAGS="$OPT_LDFLAGS -static"
make -j "$NB_PROC"

# ========================= GATE: memcached static linkage =========================
fail() { echo "MEMCACHED GATE FAILED: $*" >&2; exit 1; }
if ! file memcached | grep -E 'statically linked|static-pie linked' >/dev/null; then
    file memcached >&2
    fail "memcached is not statically linked"
fi
echo "memcached gates: OK"

strip --strip-unneeded memcached
make install
SCRIPT

# =============================================================================
# libmemcached client (static, PIC, no SASL) — embedded into memcached.so.
# Replaces Alpine's libmemcached package: drops the 14 mem* CLI tools, libevent
# (which drags in system OpenSSL 3) and libsasl/gdbm from the runtime image.
# =============================================================================
RUN --mount=type=cache,target=/ccache <<'SCRIPT'
set -eu
. /tmp/env.sh

git clone --depth 1 -b "${LIBMEMCACHED_VERSION}" https://github.com/awesomized/libmemcached.git /tmp/libmemcached
cd /tmp/libmemcached
mkdir -p build && cd build
cmake \
    -DCMAKE_INSTALL_PREFIX=/usr/local/libmemcached \
    -DCMAKE_INSTALL_LIBDIR=lib \
    -DCMAKE_BUILD_TYPE=Release \
    -DBUILD_SHARED_LIBS=OFF \
    -DBUILD_TESTING=OFF \
    -DBUILD_DOCS=OFF \
    -DENABLE_SASL=OFF \
    -DENABLE_DTRACE=OFF \
    -DENABLE_MEMASLAP=OFF \
    -DENABLE_OPENSSL_CRYPTO=OFF \
    -DENABLE_HASH_HSIEH=ON \
    -DENABLE_HASH_FNV64=ON \
    -DENABLE_HASH_MURMUR=ON \
    -DCMAKE_C_FLAGS="$OPT_CFLAGS -fPIC" \
    -DCMAKE_CXX_FLAGS="$OPT_CFLAGS -fPIC" \
    -DCMAKE_EXE_LINKER_FLAGS="$OPT_LDFLAGS" \
    -DCMAKE_SHARED_LINKER_FLAGS="$OPT_LDFLAGS" \
    ..
make -j "$NB_PROC"
make install

fail() { echo "LIBMEMCACHED GATE FAILED: $*" >&2; exit 1; }

# ========================= GATE 1/4: static install artifacts =========================
for a in libmemcached libmemcachedutil libhashkit; do
    test -f "/usr/local/libmemcached/lib/${a}.a" || fail "${a}.a missing"
done
test -f /usr/local/libmemcached/include/libmemcached/memcached.h || fail "memcached.h missing"
if [ -n "$(find /usr/local/libmemcached/lib -name '*.so*')" ]; then
    fail "shared libraries built, expected static only"
fi

# p9y (platform shim) is a PRIVATE dependency: depending on its upstream library
# type it is either merged into libmemcached.a or shipped as a separate archive.
# If a separate archive exists, make sure it is installed and linked last.
if [ ! -f /usr/local/libmemcached/lib/libp9y.a ]; then
    P9Y_A=$(find /tmp/libmemcached/build -name 'libp9y.a' -type f | head -n1)
    if [ -n "$P9Y_A" ]; then cp "$P9Y_A" /usr/local/libmemcached/lib/libp9y.a; fi
fi
LM_LIBS="-lmemcachedutil -lmemcached -lhashkit"
if [ -f /usr/local/libmemcached/lib/libp9y.a ]; then LM_LIBS="$LM_LIBS -lp9y"; fi

# PECL memcached discovers the library ONLY via pkg-config and takes the link
# line verbatim from Libs. Static archives need dependency order:
# util -> core -> hashkit (-> p9y) -> C++ runtime.
sed -i "s|^Libs: .*|Libs: -L\${libdir} ${LM_LIBS} -lstdc++|" \
    /usr/local/libmemcached/lib/pkgconfig/libmemcached.pc

# ========================= GATE 2/4: pkg-config identity + link line =========================
export PKG_CONFIG_PATH=/usr/local/libmemcached/lib/pkgconfig
pkg-config --exists libmemcached || fail "pkg-config cannot find libmemcached"
test "$(pkg-config --modversion libmemcached)" = "${LIBMEMCACHED_VERSION}" || fail "pkg-config version mismatch"
pkg-config --libs libmemcached | grep -- '-lhashkit' >/dev/null || fail "link line incomplete: hashkit"
pkg-config --libs libmemcached | grep -- '-lstdc++' >/dev/null || fail "link line incomplete: stdc++"

# ========================= GATE 3/4: SASL compiled out =========================
if grep -RE '#define LIBMEMCACHED_WITH_SASL_SUPPORT[[:space:]]+1' /usr/local/libmemcached/include/; then
    fail "SASL support compiled in"
fi
if nm /usr/local/libmemcached/lib/libmemcached.a | grep 'sasl_client_init'; then
    fail "SASL symbols present"
fi

# ========================= GATE 4/4: static link completeness probe =========================
# The PHP extension is linked WITHOUT -z defs, so a missing archive would only
# fail later at dlopen. Probe both link modes here; -z defs forces full symbol
# resolution at link time and catches any incomplete archive list.
cat > /tmp/lm-probe.c <<'EOF'
#include <libmemcached/memcached.h>
int main(void) {
    memcached_st *m = memcached_create(NULL);
    if (m == NULL) return 1;
    memcached_free(m);
    return 0;
}
EOF
cc -fPIC /tmp/lm-probe.c -o /tmp/lm-probe $(pkg-config --cflags --libs libmemcached) || fail "static link probe (executable) failed"
/tmp/lm-probe || fail "memcached_create runtime probe failed"
cc -shared -fPIC /tmp/lm-probe.c -o /tmp/lm-probe.so $(pkg-config --cflags --libs libmemcached) -Wl,-z,defs || fail "static link probe (shared, -z defs) failed"
echo "libmemcached gates: OK"
SCRIPT

# =============================================================================
# OpenSSL (shared; private prefix, resolved via RPATH — system OpenSSL 3.x is
# purged from the runtime stage once nothing depends on it)
# =============================================================================
RUN --mount=type=cache,target=/ccache <<'SCRIPT'
set -eu
. /tmp/env.sh

wget -O /tmp/openssl.tar.gz --tries=3 "https://github.com/openssl/openssl/releases/download/openssl-${OPENSSL_VERSION}/openssl-${OPENSSL_VERSION}.tar.gz"
wget -O /tmp/openssl.tar.gz.sha256 --tries=3 "https://github.com/openssl/openssl/releases/download/openssl-${OPENSSL_VERSION}/openssl-${OPENSSL_VERSION}.tar.gz.sha256"
echo "$(awk '{print $1}' /tmp/openssl.tar.gz.sha256)  /tmp/openssl.tar.gz" | sha256sum -c -
tar xzf /tmp/openssl.tar.gz -C /tmp
cd "/tmp/openssl-${OPENSSL_VERSION}"

LDFLAGS="$OPT_LDFLAGS -Wl,-rpath,/usr/local/ssl/lib64 -Wl,-rpath,/usr/local/ssl/lib" ./config \
    --prefix=/usr/local/ssl \
    --openssldir=/usr/local/ssl \
    shared \
    enable-quic enable-tfo enable-ktls no-tests \
    -O3 -march="${MARCH}" -mtune="${MTUNE}" -pipe -fomit-frame-pointer \
    ${HARDENING_CFLAGS} \
    -DOPENSSL_TLS_SECURITY_LEVEL=3 -fuse-ld=mold ${LTO_FLAG}
make -j "$NB_PROC"
make install_sw install_ssldirs
SCRIPT

# =============================================================================
# curl-impersonate (BoringSSL; flags from env.sh, ccache disabled via CC/CXX override)
#
# Single-copy layout: the whole impersonate stack (BoringSSL, nghttp2/3, ngtcp2,
# libidn2, c-ares) lives ONLY in libcurl-impersonate.so. The curl tool is linked
# against that shared library instead of carrying its own static copy, which
# removes ~20 MB of duplicated code from the runtime image. PHP (ext-curl) and
# the CLI/healthcheck therefore share one single curl implementation.
#
# Flag plumbing: the upstream superbuild does NOT forward linker flags to the
# curl subproject, and forwards compile flags only to BoringSSL and curl itself
# (c-ares/zlib/zstd/brotli/nghttp2/nghttp3/ngtcp2 would otherwise be built with
# plain -O3 and no hardening). Three source patches below close those gaps;
# libidn2/libunistring are Autotools-based and take the flags from the env.
# =============================================================================
RUN <<'SCRIPT'
set -eu
apk add --no-cache --virtual .curl-build-deps \
    build-base linux-headers cmake ninja make patch autoconf automake pkgconfig libtool gperf \
    xz-libs xz-dev xz-static python3 python3-dev go bzip2 unzip git curl bash ca-certificates patchelf

. /tmp/env.sh
export CC=gcc CXX=g++

cd /tmp
git clone --depth 1 -b "v${CURL_VERSION}" https://github.com/lexiforest/curl-impersonate.git /tmp/curl-impersonate
cd /tmp/curl-impersonate

# Patch 1: upstream hardcodes -DBUILD_STATIC_CURL=ON (no cache option). curl's
# own CMake selects libcurl_shared for the tool when BUILD_STATIC_CURL=OFF and
# BUILD_SHARED_LIBS=ON, so flipping this single flag de-duplicates the stack.
sed -i 's/-DBUILD_STATIC_CURL=ON/-DBUILD_STATIC_CURL=OFF/' CMakeLists.txt

# Patch 2: forward our linker flags into the curl subproject. This list is used
# ONLY by the curl ExternalProject, so nothing else changes.
sed -i 's|"-DCMAKE_CXX_FLAGS=${_curl_cxx_flags}"|"-DCMAKE_CXX_FLAGS=${_curl_cxx_flags}" "-DCMAKE_EXE_LINKER_FLAGS=${CMAKE_EXE_LINKER_FLAGS}" "-DCMAKE_SHARED_LINKER_FLAGS=${CMAKE_SHARED_LINKER_FLAGS}"|' CMakeLists.txt

# Patch 3: forward our compile flags to every superbuild dependency. BoringSSL
# keeps its own -DCMAKE_C_FLAGS (it comes AFTER _common_cmake_args, and the last
# -D wins in CMake), so its upstream warning suppressions are preserved.
sed -i 's|^  -DCMAKE_POSITION_INDEPENDENT_CODE=ON$|  -DCMAKE_POSITION_INDEPENDENT_CODE=ON "-DCMAKE_C_FLAGS=${CMAKE_C_FLAGS}" "-DCMAKE_CXX_FLAGS=${CMAKE_CXX_FLAGS}"|' CMakeLists.txt

# ========================= GATE 1/7: source patches applied =========================
fail() { echo "CURL GATE FAILED: $*" >&2; exit 1; }
grep -- '-DBUILD_STATIC_CURL=OFF' CMakeLists.txt >/dev/null || fail "BUILD_STATIC_CURL patch not applied"
if grep -- '-DBUILD_STATIC_CURL=ON' CMakeLists.txt >/dev/null; then
    fail "BUILD_STATIC_CURL=ON still present (upstream layout changed?)"
fi
grep -- '-DBUILD_SHARED_LIBS=ON' CMakeLists.txt >/dev/null || fail "shared libcurl must stay enabled"
grep -F -- '"-DCMAKE_EXE_LINKER_FLAGS=${CMAKE_EXE_LINKER_FLAGS}"' CMakeLists.txt >/dev/null || fail "exe linker flag forwarding not applied (anchor changed?)"
grep -F -- '"-DCMAKE_SHARED_LINKER_FLAGS=${CMAKE_SHARED_LINKER_FLAGS}"' CMakeLists.txt >/dev/null || fail "shared linker flag forwarding not applied (anchor changed?)"
grep -F -- '"-DCMAKE_C_FLAGS=${CMAKE_C_FLAGS}"' CMakeLists.txt >/dev/null || fail "dependency compile flag forwarding not applied (anchor changed?)"

mkdir -p /tmp/curl-install

BUILD_ARGS="-DCMAKE_INSTALL_PREFIX=/tmp/curl-install \
  -DCURL_CA_PATH=/etc/ssl/certs \
  -DCURL_CA_BUNDLE=/etc/ssl/certs/ca-certificates.crt \
  -DCURL_IMPERSONATE_VERSION=${CURL_VERSION} \
  -DCMAKE_C_FLAGS=\"$OPT_CFLAGS -fPIC\" \
  -DCMAKE_CXX_FLAGS=\"$OPT_CFLAGS -fPIC\" \
  -DCMAKE_EXE_LINKER_FLAGS=\"$OPT_LDFLAGS\" \
  -DCMAKE_SHARED_LINKER_FLAGS=\"$OPT_LDFLAGS\""

# libidn2 + bundled libunistring: build-libidn2.sh calls configure without an
# explicit CFLAGS= assignment, so Autotools picks these up from the environment.
CFLAGS="$OPT_CFLAGS -fPIC" CXXFLAGS="$OPT_CFLAGS -fPIC" LDFLAGS="$OPT_LDFLAGS" \
    make prepare-libidn2 BUILD_DIR=build JOBS="$NB_PROC"
make build BUILD_DIR=build CMAKE_CONFIGURE_ARGS="$BUILD_ARGS" JOBS="$NB_PROC"
make checkbuild BUILD_DIR=build CMAKE_CONFIGURE_ARGS="$BUILD_ARGS" JOBS="$NB_PROC"
make install-strip BUILD_DIR=build CMAKE_CONFIGURE_ARGS="$BUILD_ARGS" JOBS="$NB_PROC"

CURL_BIN=/tmp/curl-install/bin/curl-impersonate
IMP_REAL=$(find /tmp/curl-install -name 'libcurl-impersonate.so.*.*' -type f | head -n1)

# ========================= GATE 2/7: artifacts present =========================
test -x "$CURL_BIN" || fail "curl-impersonate binary missing"
test -n "$IMP_REAL" || fail "shared libcurl-impersonate missing"
IMP_DIR=$(dirname "$IMP_REAL")
IMP_BASE=$(basename "$IMP_REAL")

# ========================= GATE 3/7: dependency toolchain provenance =========================
# These archives are linked INTO libcurl-impersonate.so, so their compile flags
# define the hardening of the final library. LTO bytecode proves our CFLAGS
# reached them (upstream would build them with plain -O3 -DNDEBUG).
if [ -n "$LTO_FLAG" ]; then
    for dep in libnghttp2 libnghttp3 libngtcp2 libcares; do
        DEP_A=$(find /tmp/curl-impersonate/build/deps/install/lib -name "${dep}.a" -type f | head -n1)
        test -n "$DEP_A" || fail "dependency archive missing: ${dep}.a"
        readelf -SW "$DEP_A" | grep '\.gnu\.lto_' >/dev/null || fail "no LTO bytecode in ${dep}.a (compile flags not forwarded)"
    done
fi

# ========================= GATE 4/7: ELF hardening (before strip) =========================
for f in "$IMP_REAL" "$CURL_BIN"; do
    readelf -lW "$f" | grep 'GNU_RELRO' >/dev/null || fail "no GNU_RELRO: $f"
    readelf -dW "$f" | grep 'NOW' >/dev/null || fail "no BIND_NOW (partial RELRO only): $f"
    readelf -lW "$f" | grep 'GNU_STACK' >/dev/null || fail "no GNU_STACK segment: $f"
    if readelf -lW "$f" | grep 'GNU_STACK' | grep 'RWE'; then
        fail "executable stack: $f"
    fi
    readelf -sW "$f" | grep '__stack_chk_fail' >/dev/null || fail "stack protector dropped: $f"
done
if ! file "$CURL_BIN" | grep -E 'pie executable|shared object' >/dev/null; then
    file "$CURL_BIN" >&2
    fail "curl tool is not PIE"
fi

# Standardize the SONAME for PHP: ext-curl links -lcurl and records libcurl.so.4.
patchelf --set-soname libcurl.so.4 "$IMP_REAL"

# Publish the standardized name in the install tree RIGHT NOW. Upstream only
# ships libcurl-impersonate.so*; without these links nothing resolves
# libcurl.so.4 here (the runtime wiring creates its own /usr/lib links later).
ln -sf "$IMP_BASE" "$IMP_DIR/libcurl.so.4"
ln -sf "$IMP_BASE" "$IMP_DIR/libcurl.so"

# The tool recorded the ORIGINAL soname at link time; retarget it to the name
# standardized above so the existing /usr/lib/libcurl.so.4 symlink resolves it.
CURL_NEEDED=$(readelf -dW "$CURL_BIN" | sed -n 's/.*NEEDED.*\[\(libcurl[^]]*\)\].*/\1/p' | head -n1)
test -n "$CURL_NEEDED" || fail "curl tool has no libcurl NEEDED entry (still static?)"
patchelf --replace-needed "$CURL_NEEDED" libcurl.so.4 "$CURL_BIN"
# CMake bakes a build-tree RUNPATH into the tool; the runtime prefix differs.
patchelf --remove-rpath "$CURL_BIN"

# install(PROGRAMS)/install(DIRECTORY) do NOT strip, even with --install --strip.
strip --strip-unneeded "$CURL_BIN"
strip --strip-unneeded "$IMP_REAL"

# ========================= GATE 5/7: single-copy linkage + no stray RPATH =========================
readelf -dW "$CURL_BIN" | grep NEEDED | grep -F 'libcurl.so.4' >/dev/null || fail "tool does not need libcurl.so.4"
if readelf -dW "$CURL_BIN" | grep -E 'RPATH|RUNPATH'; then
    fail "curl tool carries a stray RPATH/RUNPATH"
fi
if readelf -dW "$CURL_BIN" | grep NEEDED | grep -E 'libssl|libcrypto|libnghttp|libngtcp|libidn|libcares'; then
    fail "tool links the impersonate deps directly, expected them inside libcurl only"
fi

# ========================= GATE 6/7: BoringSSL backend identity =========================
if ! strings "$IMP_REAL" | grep 'BoringSSL' >/dev/null; then
    fail "BoringSSL signature missing (wrong TLS backend linked?)"
fi

# ========================= GATE 7/7: functional probe of the thin binary =========================
# Capture both streams: musl reports loader/relocation errors on stderr, and a
# blind pipe would hide the actual reason for a failure.
if ! PROBE_OUT=$(LD_LIBRARY_PATH="$IMP_DIR" "$CURL_BIN" -V 2>&1); then
    echo "$PROBE_OUT" >&2
    ldd "$CURL_BIN" >&2 || true
    fail "thin curl binary failed to run against the shared library"
fi
echo "$PROBE_OUT" | grep 'BoringSSL' >/dev/null || { echo "$PROBE_OUT" >&2; fail "BoringSSL not reported by the thin binary"; }
echo "$PROBE_OUT" | grep "curl-impersonate/${CURL_VERSION}" >/dev/null || { echo "$PROBE_OUT" >&2; fail "impersonate version identity missing (expected curl-impersonate/${CURL_VERSION})"; }
echo "curl gates: OK"

apk del .curl-build-deps
SCRIPT

# =============================================================================
# freenginx: modules, source, fingerprint patches, build
# =============================================================================
RUN git clone --depth 1 ${HEADERS_MORE_URL} /tmp/ngx_headers_more

RUN wget -O - --tries=3 https://freenginx.org/download/freenginx-${NGINX_VERSION}.tar.gz | tar zxf - -C /tmp

# Fingerprinting patches: strip Server header (h1/h2/h3) + error-page footer.
RUN <<'SCRIPT'
set -eu
cd "/tmp/freenginx-${NGINX_VERSION}"

h1=src/http/ngx_http_header_filter_module.c
h2=src/http/v2/ngx_http_v2_filter_module.c
h3=src/http/v3/ngx_http_v3_filter_module.c
sp=src/http/ngx_http_special_response.c

for f in "$h1" "$h2" "$h3"; do
    grep -q 'r->headers_out.server == NULL' "$f" || \
        { echo "ERROR: pattern not found in $f — update the patch" >&2; exit 1; }
    sed -i 's@r->headers_out.server == NULL@0@g' "$f"
done

grep -Eq '"<hr><center>"[[:space:]]+NGINX_(VER_BUILD|VER|NAME)[[:space:]]+"</center>"' "$sp" || \
    { echo "ERROR: footer pattern not found in $sp" >&2; exit 1; }
sed -E -i 's@"<hr><center>"[[:space:]]+NGINX_(VER_BUILD|VER|NAME)[[:space:]]+"</center>"@@g' "$sp"

# ========================= GATE: fingerprint patches applied =========================
if grep -q 'r->headers_out.server == NULL' "$h1" "$h2" "$h3" || grep -q '<hr><center>' "$sp"; then
    echo "GATE FAILED: fingerprinting patches were not applied" >&2; exit 1
fi
echo "fingerprinting patches: OK"
SCRIPT

# Configure + build freenginx
RUN --mount=type=cache,target=/ccache \
    . /tmp/env.sh && \
    cd "/tmp/freenginx-${NGINX_VERSION}" && \
    ./configure \
        --prefix=/usr/share/nginx --sbin-path=/usr/sbin/nginx \
        --conf-path=/etc/nginx/nginx.conf \
        --error-log-path=/var/log/nginx/error.log \
        --http-log-path=/var/log/nginx/access.log \
        --pid-path=/var/run/nginx.pid \
        --lock-path=/var/run/nginx.lock \
        --http-client-body-temp-path=/var/lib/nginx/tmp/client_body \
        --http-proxy-temp-path=/var/lib/nginx/tmp/proxy \
        --http-fastcgi-temp-path=/var/lib/nginx/tmp/fastcgi \
        --http-uwsgi-temp-path=/var/lib/nginx/tmp/uwsgi \
        --http-scgi-temp-path=/var/lib/nginx/tmp/scgi \
        --with-compat --with-http_auth_request_module --with-http_gunzip_module \
        --with-http_gzip_static_module --with-http_realip_module --with-http_secure_link_module \
        --with-http_slice_module --with-http_ssl_module --with-http_sub_module \
        --with-http_v2_module --with-http_v3_module \
        --without-http_autoindex_module --without-http_browser_module --without-http_empty_gif_module \
        --without-http_memcached_module --without-http_split_clients_module --without-http_ssi_module \
        --without-http_userid_module --with-file-aio --with-threads \
        --add-module=/tmp/ngx_brotli --add-module=/tmp/ngx_headers_more \
        --with-cc-opt="-I/usr/local/ssl/include -I/usr/local/zlib-ng/include -I/usr/local/pcre2/include $OPT_CFLAGS -fPIE -Wno-error=strict-aliasing -Wno-error=vla-parameter" \
        --with-ld-opt="-L/usr/local/ssl/lib64 -L/usr/local/ssl/lib -L/usr/local/zlib-ng/lib -L/usr/local/pcre2/lib -Wl,-rpath,/usr/local/ssl/lib64 -Wl,-rpath,/usr/local/ssl/lib -fuse-ld=mold -Wl,-pie $OPT_LDFLAGS" \
        --with-pcre-jit && \
    make -j "$NB_PROC"

# nginx gates (symbol gates on unstripped binary; no grep -q on pipes: SIGPIPE).
RUN --mount=type=cache,target=/ccache <<'SCRIPT'
set -eu
. /tmp/env.sh
cd "/tmp/freenginx-${NGINX_VERSION}"
BIN=objs/nginx

fail() { echo "NGINX GATE FAILED: $*" >&2; exit 1; }

# ========================= GATE 1/5: linked component identity =========================

strings /usr/local/ssl/lib*/libcrypto.so | grep "OpenSSL ${OPENSSL_VERSION}" >/dev/null || \
    fail "OpenSSL ${OPENSSL_VERSION} not found in libcrypto"
readelf -dW "$BIN" | grep 'libssl' >/dev/null || fail "nginx is not linked against libssl"
strings "$BIN" | grep 'zlib-ng' >/dev/null || fail "zlib-ng signature missing"
grep -Eq "^#define PCRE2_MAJOR[[:space:]]+${PCRE_VERSION%%.*}$" /usr/local/pcre2/include/pcre2.h || \
    fail "PCRE2 ${PCRE_VERSION} header major mismatch"
grep -Eq "^#define PCRE2_MINOR[[:space:]]+${PCRE_VERSION##*.}$" /usr/local/pcre2/include/pcre2.h || \
    fail "PCRE2 ${PCRE_VERSION} header minor mismatch"
readelf -sW "$BIN" | grep 'pcre2_jit_compile' >/dev/null || fail "PCRE2 JIT missing"
if readelf -dW "$BIN" | grep 'libpcre2'; then
    fail "PCRE2 is linked dynamically, expected static"
fi

# ========================= GATE 2/5: ELF hardening =========================
file "$BIN" | grep 'pie executable' >/dev/null || fail "binary is not PIE"
readelf -lW "$BIN" | grep 'GNU_RELRO' >/dev/null || fail "no GNU_RELRO segment"
readelf -dW "$BIN" | grep 'NOW' >/dev/null || fail "no BIND_NOW (partial RELRO only)"
readelf -lW "$BIN" | grep 'GNU_STACK' >/dev/null || fail "no GNU_STACK segment"
if readelf -lW "$BIN" | grep 'GNU_STACK' | grep 'RWE'; then
    fail "executable stack"
fi
readelf -sW "$BIN" | grep '__stack_chk_fail' >/dev/null || fail "stack protector dropped"

# ========================= GATE 3/5: toolchain provenance (LTO/CFI) =========================
if [ -n "$LTO_FLAG" ]; then
    readelf -SW objs/src/core/nginx.o | grep '\.gnu\.lto_' >/dev/null || fail "no LTO bytecode in nginx.o"
fi

# CFI: gate our objects; final-binary CET note is lost at link (distro crt unmarked).
if [ -n "$CFI_FLAGS" ]; then
    case "$(uname -m)" in
        x86_64)
            readelf -n objs/src/core/nginx.o | grep 'IBT' >/dev/null || fail "IBT missing in nginx.o"
            readelf -n objs/src/core/nginx.o | grep 'SHSTK' >/dev/null || fail "SHSTK missing in nginx.o"
            readelf -n "$BIN" | grep 'IBT' >/dev/null || \
                echo "NOTE: CET note lost at link time (unmarked distro crt objects)"
            ;;
        aarch64)
            readelf -n objs/src/core/nginx.o | grep 'BTI' >/dev/null || fail "BTI missing in nginx.o"
            readelf -n objs/src/core/nginx.o | grep 'PAC' >/dev/null || fail "PAC missing in nginx.o"
            readelf -n "$BIN" | grep 'BTI' >/dev/null || \
                echo "NOTE: BTI note lost at link time (unmarked OpenSSL asm / distro crt)"
            ;;
    esac
fi

# ========================= GATE 4/5: FORTIFY behaviour probe =========================
cat > /tmp/fortify-probe.c <<'EOF'
#include <stdlib.h>
#include <string.h>
int main(void) {
    char *b = malloc(4);
    volatile char sink;
    if (!b) return 2;
    memcpy(b, "aaaaaaaa", 8);
    sink = b[0];
    (void)sink;
    return 0;
}
EOF
cc $OPT_CFLAGS -o /tmp/fortify-probe /tmp/fortify-probe.c
if /tmp/fortify-probe; then
    fail "FORTIFY probe survived an out-of-bounds copy"
fi
echo "nginx gates: OK"

# ========================= GATE 5/5: strip last, then install =========================
strip --strip-unneeded "$BIN"
make install
/usr/sbin/nginx -V
ccache -s
SCRIPT

# =============================================================================
# PHP core
# =============================================================================

# FFI not built (no code uses it).
# libmemcached/cyrus-sasl dev packages are gone: the client is built above.
RUN apk add --no-cache \
        autoconf xz \
        libxml2-dev sqlite-dev oniguruma-dev tidyhtml-dev \
        libsodium-dev icu-dev \
        libpng-dev libjpeg-turbo-dev freetype-dev libwebp-dev libavif-dev \
        zstd-dev brotli-dev

RUN --mount=type=cache,target=/ccache <<'SCRIPT'
set -eu
. /tmp/env.sh

# libcurl.so / libcurl.so.4 already exist from the curl step; re-point them at
# the upstream soname chain for clarity (idempotent).
cd /tmp/curl-install/lib
ln -sf libcurl-impersonate.so libcurl.so
ln -sf libcurl-impersonate.so libcurl.so.4
CURL_BASE_VERSION=$(sed -n 's/^#define LIBCURL_VERSION "\(.*\)"/\1/p' /tmp/curl-install/include/curl/curlver.h)
test -n "$CURL_BASE_VERSION"
mkdir -p pkgconfig
cat > pkgconfig/libcurl.pc <<EOF
prefix=/tmp/curl-install
exec_prefix=\${prefix}
libdir=\${prefix}/lib
includedir=\${prefix}/include

Name: libcurl
Description: Library to transfer files with URLs (curl-impersonate)
Version: ${CURL_BASE_VERSION}
Libs: -L\${libdir} -lcurl
Cflags: -I\${includedir}
supported_features=SSL IPv6 libz brotli zstd AsynchDNS HTTP2 HTTP3 IDN alt-svc
EOF

cd /tmp
export PKG_CONFIG_PATH="/usr/local/pcre2/lib/pkgconfig:/usr/local/ssl/lib64/pkgconfig:/usr/local/ssl/lib/pkgconfig:/usr/local/zlib-ng/lib/pkgconfig:/tmp/curl-install/lib/pkgconfig"
export LD_LIBRARY_PATH="/usr/local/ssl/lib64:/usr/local/ssl/lib:/tmp/curl-install/lib"
export CFLAGS="$OPT_CFLAGS -fPIE"
export CXXFLAGS="$OPT_CFLAGS -fPIE"
export LDFLAGS="-Wl,-z,relro -Wl,-z,now -Wl,-z,noexecstack -Wl,--build-id=sha1 -Wl,-rpath,/usr/local/ssl/lib64 -Wl,-rpath,/usr/local/ssl/lib $CFI_FLAGS $LTO_FLAG -fuse-ld=mold"
export EXTRA_LDFLAGS_PROGRAM="-Wl,-pie -Wl,-z,defs"
export EXTENSION_DIR=/usr/local/php/lib/php/extensions

wget -O /tmp/php.tar.xz --tries=3 "https://www.php.net/distributions/php-${PHP_VERSION}.tar.xz"
tar xJf /tmp/php.tar.xz -C /tmp
cd "/tmp/php-${PHP_VERSION}"

# Unversioned config paths; ARG PHP_VERSION is the single source of truth.
# JIT compiled out entirely (--disable-opcache-jit); PCRE JIT stays enabled.
./configure \
    --prefix=/usr/local/php \
    --with-libdir=lib \
    --with-config-file-path=/etc/php \
    --with-config-file-scan-dir=/etc/php/conf.d \
    --enable-option-checking=fatal \
    --enable-cli \
    --enable-fpm \
    --with-fpm-user=nginx \
    --with-fpm-group=nginx \
    --disable-cgi \
    --disable-phpdbg \
    --without-pear \
    --enable-ctype \
    --enable-tokenizer \
    --enable-phar \
    --enable-fileinfo \
    --enable-dom \
    --enable-xml \
    --enable-xmlreader \
    --enable-xmlwriter \
    --enable-simplexml \
    --enable-mbstring \
    --enable-intl \
    --with-iconv \
    --with-curl \
    --with-openssl \
    --with-sodium \
    --with-zlib \
    --with-external-pcre \
    --with-pcre-jit \
    --disable-opcache-jit \
    --with-sqlite3 \
    --with-pdo-sqlite \
    --with-tidy \
    --enable-gd \
    --with-jpeg \
    --with-freetype \
    --with-webp \
    --with-avif \
    --enable-calendar \
    --enable-shmop

make -j "$NB_PROC"
make install

# With --with-external-pcre, PHP_INSTALL_HEADERS installs php_pcre.h only.
# php_pcre.h includes "pcre2.h", so PECL builds need it next to php_pcre.h.
# Must be a real file: /usr/local/pcre2 is not copied into the runtime stage.
cp /usr/local/pcre2/include/pcre2.h /usr/local/php/include/php/ext/pcre/pcre2.h

PHP_BIN=/usr/local/php/bin/php
FPM_BIN=/usr/local/php/sbin/php-fpm
fail() { echo "PHP GATE FAILED: $*" >&2; exit 1; }

# ========================= GATE 1/7: artifact, version, extension set =========================
"$PHP_BIN" -v | grep "PHP ${PHP_VERSION} " >/dev/null || fail "version mismatch"
"$PHP_BIN" -v | grep 'Zend OPcache' >/dev/null || fail "opcache missing"
"$FPM_BIN" -v >/dev/null || fail "php-fpm not runnable"

for ext in ctype tokenizer Phar fileinfo dom xml xmlreader xmlwriter SimpleXML mbstring intl iconv curl openssl sodium zlib pcre sqlite3 pdo_sqlite tidy gd calendar shmop session posix filter; do
    "$PHP_BIN" -m | grep -ix "$ext" >/dev/null || fail "extension missing: $ext"
done

if "$PHP_BIN" -m | grep -ix FFI >/dev/null; then
    fail "FFI extension must not be built"
fi

# ========================= GATE 2/7: linked component identity =========================
"$PHP_BIN" -r 'exit(str_contains(curl_version()["ssl_version"], "BoringSSL") ? 0 : 1);' || fail "curl is not impersonate/BoringSSL"
"$PHP_BIN" -r 'exit(str_contains(OPENSSL_VERSION_TEXT, getenv("OPENSSL_VERSION")) ? 0 : 1);' || fail "OpenSSL version mismatch"
"$PHP_BIN" -r 'exit(str_contains(ZLIB_VERSION, "zlib-ng") ? 0 : 1);' || fail "zlib-ng not linked"

# External PCRE2: runtime version from pcre2_config(); JIT must be compiled in.
"$PHP_BIN" -r 'exit(str_starts_with(PCRE_VERSION, getenv("PCRE_VERSION")) ? 0 : 1);' || fail "PCRE2 version mismatch (expected external ${PCRE_VERSION})"
"$PHP_BIN" -r 'exit((int) ini_get("pcre.jit") === 1 ? 0 : 1);' || fail "PCRE JIT disabled"
readelf -sW "$PHP_BIN" | grep 'pcre2_jit_compile' >/dev/null || fail "PCRE2 JIT symbol missing"

# opcache JIT compiled out: its INI entries must not exist at all.
"$PHP_BIN" -r 'exit(ini_get("opcache.jit") === false ? 0 : 1);' || fail "opcache JIT must be compiled out"

PCRE_HDR=/usr/local/php/include/php/ext/pcre/pcre2.h
test -f "$PCRE_HDR" || fail "pcre2.h missing from installed PHP headers"
test ! -L "$PCRE_HDR" || fail "pcre2.h must be a regular file (symlink would dangle in runtime)"
grep -Eq "#define PCRE2_MAJOR[[:space:]]+${PCRE_VERSION%%.*}$" "$PCRE_HDR" || fail "installed pcre2.h major mismatch"
grep -Eq "#define PCRE2_MINOR[[:space:]]+${PCRE_VERSION##*.}$" "$PCRE_HDR" || fail "installed pcre2.h minor mismatch"

# ========================= GATE 3/7: ELF hardening + static PCRE2 (before strip) =========================
for BIN in "$PHP_BIN" "$FPM_BIN"; do
    file "$BIN" | grep 'pie executable' >/dev/null || fail "binary is not PIE: $BIN"
    readelf -lW "$BIN" | grep 'GNU_RELRO' >/dev/null || fail "no GNU_RELRO: $BIN"
    readelf -dW "$BIN" | grep 'NOW' >/dev/null || fail "no BIND_NOW: $BIN"
    readelf -lW "$BIN" | grep 'GNU_STACK' >/dev/null || fail "no GNU_STACK: $BIN"
    if readelf -lW "$BIN" | grep 'GNU_STACK' | grep 'RWE'; then
        fail "executable stack: $BIN"
    fi
    readelf -sW "$BIN" | grep '__stack_chk_fail' >/dev/null || fail "stack protector dropped: $BIN"
    if readelf -dW "$BIN" | grep 'libpcre2'; then
        fail "PCRE2 is linked dynamically, expected static: $BIN"
    fi
done

# ========================= GATE 4/7: toolchain provenance (LTO/CFI) =========================
if [ -n "$LTO_FLAG" ]; then
    readelf -SW main/main.o | grep '\.gnu\.lto_' >/dev/null || fail "no LTO bytecode in main.o"
fi

if [ -n "$CFI_FLAGS" ]; then
    case "$(uname -m)" in
        x86_64)
            readelf -n main/main.o | grep 'IBT' >/dev/null || fail "IBT missing in main.o"
            readelf -n main/main.o | grep 'SHSTK' >/dev/null || fail "SHSTK missing in main.o"
            ;;
        aarch64)
            readelf -n main/main.o | grep 'BTI' >/dev/null || fail "BTI missing in main.o"
            readelf -n main/main.o | grep 'PAC' >/dev/null || fail "PAC missing in main.o"
            ;;
    esac
fi

# ========================= GATE 5/7: compiler behaviour probes =========================
cat > /tmp/ftrapv-probe.c <<'EOF'
#include <limits.h>
int main(void) { volatile int x = INT_MAX; volatile int y = x + 1; (void)y; return 0; }
EOF
cc $OPT_CFLAGS -o /tmp/ftrapv-probe /tmp/ftrapv-probe.c
if /tmp/ftrapv-probe; then
    fail "-ftrapv probe survived a signed overflow"
fi

cat > /tmp/php-fortify-probe.c <<'EOF'
#include <stdlib.h>
#include <string.h>
int main(void) {
    char *b = malloc(4);
    volatile char sink;
    if (!b) return 2;
    memcpy(b, "aaaaaaaa", 8);
    sink = b[0];
    (void)sink;
    return 0;
}
EOF
cc $OPT_CFLAGS -o /tmp/php-fortify-probe /tmp/php-fortify-probe.c
if /tmp/php-fortify-probe; then
    fail "FORTIFY probe survived an out-of-bounds copy"
fi

# ========================= GATE 6/7: functional smoke =========================
"$PHP_BIN" -r '$x = \Dom\XMLDocument::createFromString("<?xml version=\"1.0\"?><rss version=\"2.0\"><channel><item><title>ok</title></item></channel></rss>", LIBXML_NOERROR | LIBXML_NOWARNING); exit($x->querySelector("item > title")->textContent === "ok" ? 0 : 1);' || fail "XML DOM smoke test failed"
"$PHP_BIN" -r 'fwrite(STDERR, "libxml2 " . LIBXML_DOTTED_VERSION . "\n");'
"$PHP_BIN" -r '$dom = \Dom\HTMLDocument::createFromString("<html><body><p>ok</p></body></html>", LIBXML_NOERROR); exit($dom->querySelector("p")->textContent === "ok" ? 0 : 1);' || fail "DOM smoke test failed"
"$PHP_BIN" -r 'exit(preg_match("/(\d{4})-(\d{2})-(\d{2})/", "2026-11-23", $m) === 1 && $m[1] === "2026" ? 0 : 1);' || fail "PCRE2 match smoke test failed"
"$PHP_BIN" -r 'exit(class_exists("SQLite3") && class_exists("NumberFormatter") && function_exists("imagecreatetruecolor") && function_exists("sodium_crypto_sign_keypair") && function_exists("tidy_parse_string") && function_exists("mb_convert_encoding") ? 0 : 1);' || fail "extension smoke test failed"
echo "php gates: OK"

# ========================= GATE 7/7: strip last =========================
strip --strip-unneeded "$PHP_BIN" "$FPM_BIN"
SCRIPT

# =============================================================================
# PHP extensions
# =============================================================================
RUN --mount=type=cache,target=/ccache <<'SCRIPT'
set -eu
. /tmp/env.sh
# patchelf: strip the RUNPATH that PHP's build system injects for the
# builder-only libmemcached prefix (see below).
apk add --no-cache patchelf
export PATH=/usr/local/php/bin:$PATH
export PKG_CONFIG_PATH="/usr/local/pcre2/lib/pkgconfig:/usr/local/ssl/lib64/pkgconfig:/usr/local/ssl/lib/pkgconfig:/tmp/curl-install/lib/pkgconfig"
export LD_LIBRARY_PATH="/usr/local/ssl/lib64:/usr/local/ssl/lib:/tmp/curl-install/lib"
export CFLAGS="$OPT_CFLAGS"
# No -Wl,-z,defs here: extensions leave pcre2_*/PHP symbols undefined and
# resolve them from the PHP binary at dlopen time (e.g. APCu -> pcre2_match).
export LDFLAGS="-Wl,-z,relro -Wl,-z,now -Wl,-z,noexecstack -Wl,--build-id=sha1 $CFI_FLAGS $LTO_FLAG -fuse-ld=mold"
fail() { echo "EXT GATE FAILED: $*" >&2; exit 1; }
EXTDIR=/usr/local/php/lib/php/extensions

# Legacy API shims for PECL sources against self-built PHP (no-ops if unused).
build_ext() {
    name="$1"
    version="$2"
    shift 2
    wget -O "/tmp/${name}.tgz" --tries=3 "https://pecl.php.net/get/${name}-${version}.tgz"
    mkdir -p "/tmp/ext-${name}"
    tar xzf "/tmp/${name}.tgz" -C "/tmp/ext-${name}" --strip-components=1
    cd "/tmp/ext-${name}"
    find . -name '*.[ch]' -exec sed -i -e 's/XtOffsetOf(/offsetof(/g' -e 's/EMPTY_SWITCH_DEFAULT_CASE()/default: ZEND_UNREACHABLE();/g' -e 's/zval_dtor(/zval_ptr_dtor_nogc(/g' -e 's/php_verror(NULL, "", /php_verror(NULL, /g' -e 's#PG(unserialize_callback_func)\[0\]#ZSTR_VAL(PG(unserialize_callback_func))[0]#g' -e 's#ZVAL_STRING(&user_func, PG(unserialize_callback_func));#ZVAL_STR(\&user_func, zend_string_dup(PG(unserialize_callback_func), false));#g' {} +
    leftovers=$(find . -name '*.[ch]' -exec grep -En 'XtOffsetOf\(|EMPTY_SWITCH_DEFAULT_CASE\(\)|zval_dtor\(|php_verror\(NULL, "", ' {} + || true)
    if [ -n "$leftovers" ]; then
        printf '%s\n' "$leftovers" >&2
        fail "${name}-${version}: removed PHP API still present after shims"
    fi
    phpize
    ./configure "$@"
    make -j "$NB_PROC"
    make install
    cd /tmp
}

build_ext apcu "$APCU_VERSION" --enable-apcu
build_ext msgpack "$MSGPACK_VERSION" --with-msgpack
build_ext zstd "$ZSTD_EXT_VERSION" --enable-zstd --with-libzstd
build_ext brotli "$BROTLI_EXT_VERSION" --enable-brotli --with-libbrotli
# libmemcached client: self-built static archives, discovered via pkg-config
# under /usr/local/libmemcached/lib/pkgconfig (see the build step above).
# The -Wfree-nonheap-object warnings at LTO link time are known GCC false
# positives: free() is guarded by is_allocated flags in libmemcached sources.
build_ext memcached "$MEMCACHED_EXT_VERSION" \
    --enable-memcached \
    --disable-memcached-session \
    --disable-memcached-sasl \
    --with-libmemcached-dir=/usr/local/libmemcached

# PHP's build system bakes a RUNPATH to the builder-only libmemcached prefix
# into the extension (--disable-rpath does not cover extension-supplied paths).
# The client is embedded statically, so no runtime search path is needed.
patchelf --remove-rpath "$EXTDIR/memcached.so"

# ========================= GATE 1/5: hardening reached every .so (before strip) =========================
for so in apcu zstd brotli memcached msgpack; do
    readelf -sW "$EXTDIR/$so.so" | grep '__stack_chk_fail' >/dev/null \
        || fail "$so.so: hardening CFLAGS not applied"
done

# ========================= GATE 2/5: memcached client embedded statically =========================
# Inspect NEEDED entries only: a RUNPATH string containing "libmemcached" is
# not a dynamic dependency.
if readelf -dW "$EXTDIR/memcached.so" | grep NEEDED | grep -E 'libmemcached|libhashkit|libsasl'; then
    fail "memcached.so links libmemcached/hashkit/sasl dynamically, expected static"
fi
STRAY_RPATH=$(readelf -dW "$EXTDIR/memcached.so" | grep -E 'RPATH|RUNPATH' || true)
if [ -n "$STRAY_RPATH" ]; then
    echo "STRAY RPATH/RUNPATH:" >&2
    echo "$STRAY_RPATH" >&2
    fail "memcached.so carries a stray RPATH/RUNPATH (patchelf did not remove it)"
fi
readelf -sW "$EXTDIR/memcached.so" | grep 'memcached_create' | grep -v UND >/dev/null || fail "libmemcached not embedded"
readelf -sW "$EXTDIR/memcached.so" | grep 'hashkit_' | grep -v UND >/dev/null || fail "libhashkit not embedded"

# Extension INI: loaded by the builder PHP for the gates below; the /tmp copy
# is staged into the runtime image by the rootfs step.
mkdir -p /etc/php/conf.d /tmp/php-conf
cat > /tmp/php-conf/00-extensions.ini <<'EOF'
extension_dir = /usr/local/php/lib/php/extensions
extension = apcu.so
extension = msgpack.so
extension = zstd.so
extension = brotli.so
extension = memcached.so
apc.enable_cli = 1
EOF
cp /tmp/php-conf/00-extensions.ini /etc/php/conf.d/00-extensions.ini

# ========================= GATE 3/5: all extensions load =========================
for ext in apcu msgpack zstd brotli memcached; do
    php -m | grep -ix "$ext" >/dev/null || fail "$ext not loaded"
done

# ========================= GATE 4/5: functional smoke =========================
php -r 'exit(function_exists("apcu_store") && function_exists("msgpack_pack") && function_exists("zstd_compress") && function_exists("brotli_compress") && class_exists("Memcached") ? 0 : 1);' || fail "extension smoke test"
# APCu calls pcre2_match() directly; symbols resolve from the PHP binary at dlopen.
php -r 'apcu_store("pcre_probe", "v"); $n = 0; foreach (new APCUIterator("/^pcre_probe$/") as $entry) { $n++; } exit($n === 1 ? 0 : 1);' || fail "APCu regex iterator (external PCRE2) smoke test failed"
php --ri memcached | grep -F "${LIBMEMCACHED_VERSION}" >/dev/null || fail "libmemcached version mismatch"
# getServerByKey() runs the ketama continuum (embedded hashkit) without any I/O.
php -r '$m = new Memcached(); $m->setOption(Memcached::OPT_LIBKETAMA_COMPATIBLE, true); $m->addServer("127.0.0.1", 11211); $s = $m->getServerByKey("probe"); exit(is_array($s) === true && $s["host"] === "127.0.0.1" ? 0 : 1);' || fail "memcached ketama/hashkit smoke test failed"
echo "ext gates: OK"

# ========================= GATE 5/5: strip last =========================
find "$EXTDIR" -name '*.so' -exec strip --strip-unneeded {} +
SCRIPT

RUN set -eu; \
    wget -O /tmp/composer.phar --tries=3 "https://getcomposer.org/download/${COMPOSER_VERSION}/composer.phar"; \
    wget -O /tmp/composer.phar.sha256sum --tries=3 "https://getcomposer.org/download/${COMPOSER_VERSION}/composer.phar.sha256sum"; \
    echo "$(awk '{print $1}' /tmp/composer.phar.sha256sum)  /tmp/composer.phar" | sha256sum -c -

# =============================================================================
# Application: vendor is baked here (builder), composer never enters runtime
# =============================================================================
COPY . /app
WORKDIR /app

RUN <<'SCRIPT'
set -eu
export PATH=/usr/local/php/bin:$PATH
export COMPOSER_ALLOW_SUPERUSER=1

php -d openssl.cafile=/etc/ssl/certs/ca-certificates.crt -d curl.cainfo=/etc/ssl/certs/ca-certificates.crt \
    /tmp/composer.phar install --no-dev --optimize-autoloader --no-interaction --classmap-authoritative

# ========================= GATE: vendor autoload works =========================
php -r 'require "/app/vendor/autoload.php";' || { echo "GATE FAILED: vendor autoload broken" >&2; exit 1; }

sed -i "s/\"version\": \".*\"/\"version\": \"${IMAGE_VERSION}\"/" /app/composer.json
grep -q "${VERSION_PLACEHOLDER}" /app/documentation/pages/static/index.html
sed -i "s/${VERSION_PLACEHOLDER}/${IMAGE_VERSION}/g" /app/documentation/pages/static/index.html
echo -n "${IMAGE_VERSION}" > /app/VERSION
chmod 444 /app/VERSION

find /app -type f \( -name '*.sh' -o -name '*.php' -o -path '*/bin/*' \) -exec sed -i 's/\r$//' {} +

# The minimal BusyBox has no "env" applet: CLI scripts must point at the PHP
# binary directly instead of resolving it through /usr/bin/env.
find /app/bin -type f -exec sed -i '1s|^#!/usr/bin/env php$|#!/usr/bin/php|' {} +
if grep -rl '^#!/usr/bin/env' /app/bin; then
    echo "GATE FAILED: env-based shebang remains in bin/" >&2; exit 1
fi
chmod +x /app/bin/*
echo "app stage: OK"
SCRIPT

# =============================================================================
# Staging: /rootfs contains EXACTLY what the runtime needs, already stripped.
# A single COPY of this tree replaces the old "copy everything, rm later"
# pattern, which left dead weight (static archives, headers, composer.phar)
# permanently in intermediate layers.
# =============================================================================
RUN <<'SCRIPT'
set -eu
mkdir -p /rootfs/usr/local /rootfs/usr/lib /rootfs/usr/bin /rootfs/usr/sbin \
         /rootfs/usr/local/bin /rootfs/etc/nginx /rootfs/etc/php/conf.d /rootfs/app

# OpenSSL: shared libs + config dirs + CLI only. Drops headers, static archives
# (*.a), pkgconfig/cmake files, misc scripts, man pages — none are used at runtime.
cp -a /usr/local/ssl /rootfs/usr/local/ssl
rm -rf /rootfs/usr/local/ssl/include /rootfs/usr/local/ssl/misc \
       /rootfs/usr/local/ssl/man /rootfs/usr/local/ssl/share \
       /rootfs/usr/local/ssl/lib*/pkgconfig /rootfs/usr/local/ssl/lib*/cmake \
       /rootfs/usr/local/ssl/lib*/*.a
find /rootfs/usr/local/ssl -name '*.so*' -type f -exec strip --strip-unneeded {} +

# PHP: binaries + extensions only. Drops include/php (~12 MB) and lib/php/build
# (~2 MB); phpize/php-config are useless without the build tree.
mkdir -p /rootfs/usr/local/php/lib/php
cp -a /usr/local/php/bin /rootfs/usr/local/php/bin
cp -a /usr/local/php/sbin /rootfs/usr/local/php/sbin
cp -a /usr/local/php/lib/php/extensions /rootfs/usr/local/php/lib/php/extensions
rm -f /rootfs/usr/local/php/bin/phpize /rootfs/usr/local/php/bin/php-config

# curl-impersonate: ONE copy of the stack (the shared library) plus the thin
# tool binary linked against it. The static libcurl-impersonate.a never leaves
# the builder. Both artifacts were stripped in the curl build step.
cp -a /tmp/curl-install/lib*/libcurl-impersonate.so* /rootfs/usr/lib/
cp -a /tmp/curl-install/bin/curl-impersonate /rootfs/usr/bin/curl

# mimalloc: shared libs, stripped.
cp -a /tmp/mimalloc-install/lib*/libmimalloc*.so* /rootfs/usr/lib/
find /rootfs/usr/lib -name 'libmimalloc*.so*' -type f -exec strip --strip-unneeded {} +

cp -a /usr/sbin/nginx /rootfs/usr/sbin/nginx
cp -a /etc/nginx/mime.types /etc/nginx/fastcgi_params /etc/nginx/scgi_params \
      /etc/nginx/uwsgi_params /etc/nginx/win-utf /etc/nginx/koi-utf /etc/nginx/koi-win \
      /rootfs/etc/nginx/
cp -a /usr/local/memcached/bin/memcached /rootfs/usr/local/bin/memcached
cp -a /busybox-mini/busybox /rootfs/usr/local/bin/busybox-mini
cp -a /tmp/php-conf/00-extensions.ini /rootfs/etc/php/conf.d/00-extensions.ini
cp -a /app/. /rootfs/app/

# ========================= GATE: no build artifacts in the runtime tree =========================
fail() { echo "ROOTFS GATE FAILED: $*" >&2; exit 1; }
if [ -n "$(find /rootfs/usr \( -name '*.a' -o -name '*.h' -o -name '*.la' \))" ]; then
    find /rootfs/usr \( -name '*.a' -o -name '*.h' -o -name '*.la' \) >&2
    fail "build artifacts leaked into rootfs"
fi
test -x /rootfs/usr/local/php/bin/php || fail "php missing"
test -x /rootfs/usr/local/php/sbin/php-fpm || fail "php-fpm missing"
test -x /rootfs/usr/sbin/nginx || fail "nginx missing"
test -x /rootfs/usr/bin/curl || fail "curl missing"
test -x /rootfs/usr/local/bin/memcached || fail "memcached missing"
test -x /rootfs/usr/local/bin/busybox-mini || fail "busybox-mini missing"
test -f /rootfs/app/vendor/autoload.php || fail "vendor missing"
test ! -e /rootfs/usr/local/php/bin/phpize || fail "phpize leaked"
echo "rootfs gates: OK"
SCRIPT

# =============================================================================
# Runtime
# =============================================================================
FROM alpine:${ALPINE_VERSION} AS runtime

ARG IMAGE_VERSION
ARG S6_OVERLAY_VERSION

ENV CURL_CA_BUNDLE=/etc/ssl/certs/ca-certificates.crt \
    SSL_CERT_FILE=/etc/ssl/certs/ca-certificates.crt

ENV LD_PRELOAD=/usr/lib/libmimalloc-secure.so \
    MIMALLOC_PURGE_DELAY=210 \
    MIMALLOC_ARENA_EAGER_COMMIT=2

# Fail fast: if the init-config oneshot (load-env / entrypoint) fails, stop the
# container instead of running with a broken cache/env; restart policy recovers.
ENV S6_BEHAVIOUR_IF_STAGE2_FAILS=2

LABEL org.opencontainers.image.title="RSS Bridge" \
      org.opencontainers.image.description="RSS-Bridge - generates web feeds for websites that don't have one" \
      org.opencontainers.image.version="${IMAGE_VERSION}" \
      org.opencontainers.image.source="https://github.com/LordArrin/rss-bridge"

# Runtime deps + users.
# ca-certificates-bundle: the prebuilt bundle is enough, update-ca-certificates
# is never run. No libmemcached package: the client is embedded into memcached.so
# (this also drops libevent, libsasl, gdbm and — via the purge below — system
# OpenSSL 3). No distro curl: /usr/bin/curl is the self-built impersonate tool.
# tzdata stays: bin/load-env copies /usr/share/zoneinfo entries.
RUN set -xe && \
    apk update && \
    apk upgrade --no-cache && \
    apk add --no-cache \
      ca-certificates-bundle \
      libxml2 sqlite-libs oniguruma tidyhtml-libs libsodium icu-libs \
      libpng freetype libjpeg-turbo libwebp libwebpdemux libwebpmux libavif \
      zstd-libs brotli-libs \
      libgcc libstdc++ libatomic \
      tzdata \
    && \
    mkdir -p \
      /var/run \
      /var/log/nginx \
      /var/lib/nginx/tmp/client_body /var/lib/nginx/tmp/proxy \
      /var/lib/nginx/tmp/fastcgi /var/lib/nginx/tmp/uwsgi /var/lib/nginx/tmp/scgi \
      /tmp/nginx \
      /run/php \
      /app/cache /app/cache/opcache \
      /etc/php/conf.d /etc/php/php-fpm.d \
      /etc/nginx/http.d /usr/share/nginx/conf \
      /var/run/memcached \
    && \
    addgroup -S nginx && \
    adduser -D -S -h /var/cache/nginx -s /sbin/nologin -G nginx nginx && \
    addgroup -S memcached && \
    adduser -D -S -h /var/cache/memcached -s /sbin/nologin -G memcached memcached && \
    chown -R nginx:nginx /app/cache && \
    addgroup nginx memcached && \
    chown memcached:nginx /var/run/memcached && \
    chmod 750 /app/cache/opcache && \
    chmod 750 /var/run/memcached && \
    rm -rf /var/cache/apk/*

# Single staged copy: no dead weight in any layer.
COPY --from=builder /rootfs/ /

# Wiring: PHP symlinks, curl-impersonate as the one and only system libcurl
# (both the CLI tool and PHP ext-curl resolve libcurl.so.4 to it), mimalloc
# preload (fail fast on a broken preload), OpenSSL CLI symlinks.
RUN set -eux; \
    ln -sf /usr/local/php/bin/php /usr/bin/php; \
    ln -sf /usr/local/php/sbin/php-fpm /usr/sbin/php-fpm; \
    IMP_LIB=$(find /usr/lib -maxdepth 1 -name 'libcurl-impersonate.so*' -type f | head -n1); \
    test -n "$IMP_LIB"; \
    ln -sf "$IMP_LIB" /usr/lib/libcurl.so.4; \
    ln -sf "$IMP_LIB" /usr/lib/libcurl.so; \
    MIM_LIB=$(find /usr/lib -maxdepth 1 -name 'libmimalloc-secure.so*' -type f | head -n1); \
    test -n "$MIM_LIB"; \
    ln -sf "$MIM_LIB" /usr/lib/libmimalloc-secure.so; \
    echo "/usr/lib/libmimalloc-secure.so" > /etc/ld.so.preload; \
    ln -sf /usr/local/ssl/bin/openssl /usr/bin/openssl; \
    ln -sf /usr/bin/openssl /usr/sbin/openssl; \
    ldconfig; \
    curl -V | grep IMPERSONATE

# =============================================================================
# s6-overlay: service tree
# =============================================================================
COPY ./s6/ /etc/s6-overlay/
RUN set -eux; \
    chmod +x \
      /etc/s6-overlay/s6-rc.d/memcached/run \
      /etc/s6-overlay/s6-rc.d/nginx/run \
      /etc/s6-overlay/s6-rc.d/php-fpm/run; \
    sed -i 's/\r$//' \
      /etc/s6-overlay/s6-rc.d/init-config/type /etc/s6-overlay/s6-rc.d/init-config/up \
      /etc/s6-overlay/s6-rc.d/cache-warmup/type /etc/s6-overlay/s6-rc.d/cache-warmup/up \
      /etc/s6-overlay/s6-rc.d/memcached/run /etc/s6-overlay/s6-rc.d/nginx/run \
      /etc/s6-overlay/s6-rc.d/php-fpm/run

# Application configs
COPY ./config/php-fpm.conf /etc/php/php-fpm.conf
COPY ./config/php-fpm-pool.conf.template /app/config/php-fpm-pool.conf.template
COPY ./config/php.ini /etc/php/conf.d/rss-bridge.ini
COPY ./config/nginx-main.conf /etc/nginx/nginx.conf
COPY ./config/nginx.conf /etc/nginx/http.d/default.conf

WORKDIR /app

# ===================== GATE: W^X ownership + CSP hash/frame-src + no versioned PHP paths =====================
# Code is root-owned, read-only for the FPM user (nginx); only /app/cache is writable.
# This contains the blast radius of a PHP/library RCE: no rewriting of index.php /
# lib / vendor / bridges, no persistence. Real secrets (/app/.bridges) are imported
# by docker-entrypoint.php as root:nginx 0640. If you edit the inline script in
# templates/base.html.php, recompute the CSP sha256 in config/nginx.conf — the gate
# below fails the build on drift instead of silently breaking the frontpage.
RUN set -eux; \
    mkdir -p /app/cache/opcache; \
    chown -R root:root /app; \
    chmod -R a+rX /app; \
    chown -R nginx:nginx /app/cache; \
    chmod 750 /app/cache /app/cache/opcache; \
    CSP_HASH="$(php -r '$t = file_get_contents("/app/templates/base.html.php"); preg_match("~<script>(.*?)</script>~s", $t, $m); echo "sha256-" . base64_encode(hash("sha256", $m[1], true));')"; \
    grep -qF "$CSP_HASH" /etc/nginx/http.d/default.conf \
      || { echo "GATE FAILED: CSP script-src hash drift; expected $CSP_HASH in config/nginx.conf" >&2; exit 1; }; \
    php -r 'require "/app/quirks/video_embed.php"; $conf = (string) file_get_contents("/etc/nginx/http.d/default.conf"); if (preg_match("~Content-Security-Policy: ([^\"]+)~", $conf, $csp) !== 1 || preg_match("~frame-src ([^;]+);~", $csp[1], $m) !== 1) { fwrite(STDERR, "GATE FAILED: CSP frame-src directive missing in config/nginx.conf\n"); exit(1); } $covered = []; foreach (preg_split("~\s+~", trim($m[1])) as $origin) { $provider = video_embed_provider($origin); if ($provider === null) { fwrite(STDERR, "GATE FAILED: CSP frame-src origin " . $origin . " is not a trusted VIDEO_EMBED_PROVIDERS host\n"); exit(1); } $covered[$provider] = true; } foreach (array_keys(VIDEO_EMBED_PROVIDERS) as $provider) { if (isset($covered[$provider]) === false) { fwrite(STDERR, "GATE FAILED: video provider " . $provider . " has no CSP frame-src origin; its embeds would be blocked\n"); exit(1); } } echo "CSP frame-src matches VIDEO_EMBED_PROVIDERS\n";'; \
    ! grep -RInE '/etc/php8[0-9]|/run/php8[0-9]|php-fpm8[0-9]' \
      /app/config /app/bin /etc/nginx/http.d /etc/php \
      || { echo "GATE FAILED: versioned PHP path leaked into configs" >&2; exit 1; }

# s6-overlay binaries (downloaded with the impersonate curl)
RUN set -eux; \
    case "$(uname -m)" in \
      x86_64)  S6_ARCH=x86_64 ;; \
      aarch64) S6_ARCH=aarch64 ;; \
      *) echo "unsupported arch for s6-overlay: $(uname -m)" >&2; exit 1 ;; \
    esac; \
    curl -fsSL -o /tmp/s6-noarch.tar.xz "https://github.com/just-containers/s6-overlay/releases/download/v${S6_OVERLAY_VERSION}/s6-overlay-noarch.tar.xz"; \
    curl -fsSL -o /tmp/s6-arch.tar.xz "https://github.com/just-containers/s6-overlay/releases/download/v${S6_OVERLAY_VERSION}/s6-overlay-${S6_ARCH}.tar.xz"; \
    tar -C / -Jxpf /tmp/s6-noarch.tar.xz; \
    tar -C / -Jxpf /tmp/s6-arch.tar.xz; \
    rm -f /tmp/s6-noarch.tar.xz /tmp/s6-arch.tar.xz; \
    test -x /init; \
    test -x /command/execlineb; \
    test -x /command/with-contenv; \
    test -x /command/importas; \
    test -x /command/s6-pause; \
    test -x /command/s6-setuidgid; \
    test -x /command/emptyenv; \
    test -x /command/export

# Security: drop the apk toolchain and orphaned system packages so nothing can
# be installed at runtime. With the self-built static libmemcached no libevent
# consumer remains, so system OpenSSL 3 (libssl3/libcrypto3/libtls3), ssl_client
# and alpine-keys become purgeable. A candidate is KEPT only if something
# OUTSIDE the candidate set still requires it; the fixpoint loop propagates
# "kept" through reverse dependencies so a kept package never loses its libs.
# apk info -r prints "<pkg>-<ver> is required by:" as a header line (filtered
# out: it contains spaces) and dependents as name-version tokens; norm() strips
# the trailing version-release pair only when a -digit segment is present.
RUN set -eux; \
    CAND="ssl_client libtls3 libssl3 libcrypto3 alpine-keys apk-tools"; \
    norm() { n="$1"; case "$n" in *-[0-9]*) n="${n%-*}"; n="${n%-*}" ;; esac; printf '%s' "$n"; }; \
    rdeps() { apk info -r "$1" 2>/dev/null | grep -E '^[A-Za-z0-9_.+-]+$' || true; }; \
    PRESENT=""; \
    for p in $CAND; do \
        if apk info -e "$p" >/dev/null 2>&1; then PRESENT="$PRESENT $p"; fi; \
    done; \
    KEEP=""; \
    for p in $PRESENT; do \
        for r in $(rdeps "$p"); do \
            rn=$(norm "$r"); \
            case " $CAND " in *" $rn "*) ;; *) KEEP="$KEEP $p"; break ;; esac; \
        done; \
    done; \
    CHANGED=1; \
    while [ "$CHANGED" = "1" ]; do \
        CHANGED=0; \
        for p in $PRESENT; do \
            case " $KEEP " in *" $p "*) continue ;; esac; \
            for r in $(rdeps "$p"); do \
                rn=$(norm "$r"); \
                case " $KEEP " in *" $rn "*) KEEP="$KEEP $p"; CHANGED=1; break ;; esac; \
            done; \
        done; \
    done; \
    PURGE=""; \
    for p in $PRESENT; do \
        case " $KEEP " in *" $p "*) ;; *) PURGE="$PURGE $p" ;; esac; \
    done; \
    if [ -n "$KEEP" ]; then echo "keeping (still required):$KEEP"; fi; \
    if [ -n "$PURGE" ]; then echo "purging:$PURGE"; apk del --purge $PURGE; fi; \
    rm -rf /sbin/apk /usr/bin/apk /usr/sbin/apk /lib/libapk.so* /usr/lib/libapk* /etc/apk /var/cache/apk /usr/share/apk; \
    find /lib/apk/db -mindepth 1 -maxdepth 1 ! -name installed -exec rm -rf {} +; \
    ldconfig

# ========================= GATE: runtime smoke + shared-library resolution =========================
# musl prints loader errors on STDERR, so 2>/dev/null would hide missing libs.
# Capture both streams. "Error relocating" is expected ONLY for PHP extensions
# (Zend symbols resolve from the PHP binary at dlopen); anywhere else it is a
# defect. This gate now also covers the thin curl tool -> libcurl.so.4 chain.
RUN set -eux; \
    php -v; \
    php-fpm -v; \
    for ext in apcu msgpack zstd brotli memcached; do php -m | grep -ix "$ext"; done; \
    nginx -t; \
    curl --version; \
    export LD_LIBRARY_PATH=/usr/local/ssl/lib64:/usr/local/ssl/lib; \
    fail=0; \
    for f in $(find /usr/bin /usr/sbin /usr/lib /usr/local /bin /sbin /command -type f 2>/dev/null); do \
      head -c 4 "$f" 2>/dev/null | grep -q ELF || continue; \
      out=$(ldd "$f" 2>&1) || true; \
      case "$out" in *"Error loading shared library"*) echo "MISSING LIB: $f" >&2; fail=1 ;; esac; \
      case "$f" in */php/extensions/*) continue ;; esac; \
      case "$out" in *"Error relocating"*) echo "UNRESOLVED SYMBOLS: $f" >&2; fail=1 ;; esac; \
    done; \
    [ "$fail" -eq 0 ] || { echo "GATE FAILED: unresolved shared libraries" >&2; exit 1; }

# =============================================================================
# BusyBox swap (LAST build step): replace the distro BusyBox with the minimal
# static-PIE build. Must run after every gate above, because those gates still
# use the full applet set (grep/find/head/sed/ln/tar/ldd). The distro symlinks
# are removed wholesale, then exactly the whitelisted applets are re-linked.
# =============================================================================
RUN set -eux; \
    BB=/usr/local/bin/busybox-mini; \
    "$BB" --list | sort > /tmp/bb-actual; \
    printf 'ash\ncat\nfalse\nkill\nmkdir\nrm\nsh\ntimeout\ntrue\n' > /tmp/bb-expected; \
    cmp /tmp/bb-expected /tmp/bb-actual || { echo "GATE FAILED: applet whitelist mismatch" >&2; diff /tmp/bb-expected /tmp/bb-actual >&2 || true; exit 1; }; \
    "$BB" ash -c 'x=$((6*7)); test "$x" = 42'; \
    "$BB" ash -c 'echo probe | { read v; test "$v" = probe; }'; \
    "$BB" ash -c 'kill -0 $$'; \
    "$BB" ash -c 'true && ! false'; \
    "$BB" mkdir -p /tmp/bb-smoke/d; \
    "$BB" ash -c 'echo hi > /tmp/bb-smoke/d/f'; \
    "$BB" cat /tmp/bb-smoke/d/f | grep -q hi; \
    "$BB" rm -rf /tmp/bb-smoke; \
    rc=0; "$BB" timeout 5 "$BB" ash -c 'exit 7' || rc=$?; \
    test "$rc" = 7; \
    for p in /bin/sh /bin/ash /bin/cat /bin/mkdir /bin/rm /bin/kill /bin/true /bin/false /usr/bin/timeout; do \
        test -e "$p" || ln -s /bin/busybox "$p"; \
    done; \
    : > /tmp/bb-drop; \
    for f in $(find /bin /sbin /usr/bin /usr/sbin -type l 2>/dev/null); do \
        case "$(readlink "$f")" in /bin/busybox|busybox) \
            case "$f" in \
                /bin/sh|/bin/ash|/bin/cat|/bin/mkdir|/bin/rm|/bin/kill|/bin/true|/bin/false|/usr/bin/timeout) ;; \
                *) printf '%s\n' "$f" >> /tmp/bb-drop ;; \
            esac ;; \
        esac; \
    done; \
    ln -f "$BB" /bin/busybox; \
    while IFS= read -r f; do "$BB" rm -f "$f"; done < /tmp/bb-drop; \
    "$BB" rm -f "$BB" /tmp/bb-drop /tmp/bb-actual /tmp/bb-expected; \
    /bin/sh -c 'mkdir -p /tmp/bb-post; echo ok > /tmp/bb-post/f; test "$(cat /tmp/bb-post/f)" = ok; rm -rf /tmp/bb-post; kill -0 $$; true && ! false; x=$((6*7)); test "$x" = 42'; \
    /usr/bin/timeout 5 /bin/sh -c 'exit 0'; \
    /bin/sh -c 'n=0; for a in $(busybox --list); do n=$((n+1)); done; test "$n" = 9'; \
    for p in /bin/sh /bin/ash /bin/cat /bin/mkdir /bin/rm /bin/kill /bin/true /bin/false /usr/bin/timeout /bin/busybox; do \
        test -x "$p" || { echo "GATE FAILED: missing applet: $p" >&2; exit 1; }; \
    done; \
    for p in /usr/bin/env /usr/bin/wget /bin/nc /usr/bin/nc /usr/bin/telnetd /sbin/telnetd \
             /bin/vi /usr/bin/vi /bin/tar /bin/gzip /usr/bin/base64 /bin/sleep /usr/bin/sleep \
             /usr/bin/find /usr/bin/xargs /bin/sed /bin/grep /usr/bin/awk /bin/chmod /bin/chown \
             /bin/cp /bin/mv /bin/ln /usr/bin/head /usr/bin/tail /usr/bin/sort /bin/dd \
             /sbin/httpd /usr/sbin/httpd /usr/bin/strings /usr/bin/xxd /usr/bin/od /usr/bin/hexdump \
             /bin/mount /bin/umount /usr/bin/chroot /sbin/ifconfig /sbin/ip /bin/ping \
             /usr/bin/nslookup /usr/bin/strace /usr/bin/lsof /sbin/syslogd /usr/bin/logger \
             /usr/bin/crontab /sbin/crond; do \
        test ! -e "$p" || { echo "GATE FAILED: applet leaked: $p" >&2; exit 1; }; \
    done; \
    test ! -e /usr/local/bin/busybox-mini; \
    echo "busybox swap gates: OK"

# App-level healthcheck (nginx + PHP-FPM), via the impersonate curl.
# Exec-form: no /bin/sh -c wrapper is spawned for the probe.
HEALTHCHECK --interval=30s --timeout=10s --start-period=10s --retries=3 \
  CMD ["curl", "-fsS", "--compressed", "http://localhost/?action=health"]

EXPOSE 80/tcp 80/udp

ENTRYPOINT ["/init"]
