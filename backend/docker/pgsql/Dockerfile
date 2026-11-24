# Mimari revizyon 4 (2026-11-24): Sail'in Postgres'i + pgvector.
# Taban BİLEREK aynı: postgres:18-alpine, çalışan yığınların kullandığı imajın özetiyle (digest) sabit — aynı ana sürüm
# (18.6) ve aynı libc (Alpine 3.24 / musl). Böylece mevcut veri klasörü (Docker volume) olduğu gibi açılır; collation
# (sıralama kuralları) libc'den geldiği için dizinler bozulmaz. Taban değişecekse KARARLAR.md → "Mimari revizyon" → 4.
# pgvector kaynaktan derlenir: with_llvm=no (JIT bit kodu yok — clang/llvm sürümü tabana bağlı olmasın), OPTFLAGS=""
# (imaj başka işlemcide de çalışsın; -march=native yok).
FROM postgres:18-alpine@sha256:d3e1620b530c944afa6e887d22eb899824da68e19c52024bf98f5220c88a65b2

ARG PGVECTOR_VERSION=0.8.7

RUN set -eux; \
    apk add --no-cache --virtual .pgvector-build git build-base; \
    git clone --branch "v${PGVECTOR_VERSION}" --depth 1 https://github.com/pgvector/pgvector.git /tmp/pgvector; \
    cd /tmp/pgvector; \
    make with_llvm=no OPTFLAGS=""; \
    make with_llvm=no install; \
    cd /; \
    rm -rf /tmp/pgvector; \
    apk del .pgvector-build
