@php($listPreview = $listPreview ?? false)
<div class="tpz-ref-product-icon tpz-ref-product-icon--photo{{ $listPreview ? ' tpz-product-list-photo' : '' }}"
     wire:key="{{ $listPreview ? 'list' : 'detail' }}-photo-{{ $productId }}"
     x-data="{
        ready: false,
        init() { this.$nextTick(() => this.fit()); },
        fit() {
            const image = this.$refs.photo;
            if (!image.complete || !image.naturalWidth || image.naturalWidth > 800 || image.naturalHeight > 800) return;
            this.ready = false;
            try {
                const scan = document.createElement('canvas');
                scan.width = image.naturalWidth;
                scan.height = image.naturalHeight;
                const context = scan.getContext('2d', { willReadFrequently: true });
                context.drawImage(image, 0, 0);
                const pixels = context.getImageData(0, 0, scan.width, scan.height).data;
                let left = scan.width, top = scan.height, right = -1, bottom = -1;
                for (let y = 0; y < scan.height; y++) {
                    for (let x = 0; x < scan.width; x++) {
                        const offset = (y * scan.width + x) * 4;
                        // Retain every visible non-white pixel, including pale edges and shadows.
                        if (pixels[offset + 3] > 0 && (pixels[offset] !== 255 || pixels[offset + 1] !== 255 || pixels[offset + 2] !== 255)) {
                            left = Math.min(left, x);
                            top = Math.min(top, y);
                            right = Math.max(right, x);
                            bottom = Math.max(bottom, y);
                        }
                    }
                }
                if (right < left) return;
                const padding = Math.max(12, Math.ceil(Math.max(right - left + 1, bottom - top + 1) * .04));
                left = Math.max(0, left - padding);
                top = Math.max(0, top - padding);
                right = Math.min(scan.width - 1, right + padding);
                bottom = Math.min(scan.height - 1, bottom + padding);
                const width = right - left + 1, height = bottom - top + 1;
                const canvas = this.$refs.fitted;
                const output = canvas.getContext('2d');
                const scale = Math.min((canvas.width - 16) / width, (canvas.height - 16) / height);
                const drawnWidth = width * scale, drawnHeight = height * scale;
                output.fillStyle = '#fff';
                output.fillRect(0, 0, canvas.width, canvas.height);
                output.drawImage(image, left, top, width, height, (canvas.width - drawnWidth) / 2, (canvas.height - drawnHeight) / 2, drawnWidth, drawnHeight);
                this.ready = true;
            } catch (error) {
                // Keep the full authenticated image when canvas fitting is unavailable.
                this.ready = false;
            }
        }
     }">
    <img x-ref="photo" x-show="!ready" x-on:load="fit()" x-on:error="ready = false"
         class="tpz-ref-product-picture" src="{{ route('product-images.show', $productId) }}"
         alt="Photo of {{ $productName }}" width="{{ $listPreview ? 80 : 160 }}" height="{{ $listPreview ? 60 : 112 }}" decoding="async" @if($listPreview) loading="lazy" @endif>
    <canvas x-ref="fitted" x-show="ready" x-cloak width="{{ $listPreview ? 160 : 320 }}" height="{{ $listPreview ? 120 : 224 }}"
            class="tpz-ref-product-fitted" role="img" aria-label="Photo of {{ $productName }}"></canvas>
</div>
