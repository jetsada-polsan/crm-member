<template>
  <div class="catalog-page">
    <DocumentHeading title="สินค้าและราคา" english-title="Product Catalog">
      <template v-if="canRequestPrices" #actions>
        <button class="btn primary" type="button" :disabled="requestingPrices || priceSyncBusy" @click="requestPrices">
          {{ requestingPrices ? 'กำลังส่งคำขอ…' : priceSyncBusy ? 'กำลังอัปเดตราคา…' : 'ดึงราคาล่าสุดจาก Bplus' }}
        </button>
        <small v-if="priceSyncMessage" class="price-sync-note" role="status">{{ priceSyncMessage }}</small>
      </template>
    </DocumentHeading>
    <dl class="catalog-facts">
      <div>
        <dt>ชุดราคา</dt>
        <dd>ราคาปกติ Bplus ชุด 0</dd>
      </div>
      <div>
        <dt>อัปเดตราคาล่าสุด</dt>
        <dd>{{ priceSyncLabel }}</dd>
      </div>
      <div>
        <dt>สินค้าที่เปิดขาย</dt>
        <dd>{{ fmt(summary.total_active_skus) }} รายการ</dd>
      </div>
    </dl>

    <!-- Search & Filter Bar -->
    <div class="head-filter catalog-filter-bar">
      <div class="search-input-wrap catalog-search-box">
        <input
          id="product-search"
          v-model="search"
          type="search"
          aria-label="ค้นหาสินค้า"
          placeholder="ชื่อสินค้า รหัส SKU หรือบาร์โค้ด"
          maxlength="120"
          @keydown.enter="applySearchOnEnter"
        />
        <button v-if="search" type="button" class="search-clear-btn" aria-label="ล้างคำค้นหา" @click="clearSearchInput">
          ✕
        </button>
      </div>

      <select
        v-model="selectedCategory"
        class="catalog-category-select"
        aria-label="กรองตามหมวดหมู่สินค้า"
        @change="applySearch"
      >
        <option value="">ทุกหมวดสินค้า ({{ fmt(summary.total_active_skus) }})</option>
        <option v-for="cat in categories" :key="cat.name" :value="cat.name">
          {{ cat.name }} ({{ fmt(cat.count) }})
        </option>
      </select>

      <select v-model.number="perPage" class="catalog-per-page-select" aria-label="จำนวนรายการต่อหน้า" @change="page = 1">
        <option :value="50">50 รายการ / หน้า</option>
        <option :value="100">100 รายการ / หน้า</option>
        <option :value="200">200 รายการ / หน้า</option>
      </select>

      <button v-if="search || selectedCategory" type="button" class="btn light catalog-reset-btn" @click="resetFilters">
        ล้างตัวกรอง
      </button>
    </div>

    <!-- Main Product Catalog List (mounts ONLY desktop table OR mobile cards so cover images never double-load) -->
    <div class="card catalog-table-card" :aria-busy="isFetching">
      <p v-if="isFetching && groupedProducts.length" class="catalog-results-status" role="status">กำลังอัปเดตผลค้นหา…</p>
      <SkeletonBlock v-if="isLoading && !groupedProducts.length" variant="table" :rows="8" />
      <div v-else-if="isError" class="panel-pad">
        <div class="error" style="margin-bottom: 0">โหลดข้อมูลสินค้าและราคาไม่สำเร็จ กรุณาลองใหม่อีกครั้ง</div>
      </div>

      <template v-else>
        <div v-if="!isMobileViewport" class="table-wrap">
          <table class="table catalog-table">
            <thead>
              <tr>
                <th scope="col" style="width: 50px; text-align: center">ลำดับ</th>
                <th scope="col" style="width: 90px; text-align: center">รูปปก</th>
                <th scope="col">ชื่อสินค้า</th>
                <th scope="col" style="width: 17%; text-align: right">ราคาหน่วยใหญ่</th>
                <th scope="col" style="width: 17%; text-align: right">ราคาหน่วยย่อย</th>
                <th scope="col" style="width: 132px; text-align: center">อัลบั้ม</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="item in groupedProducts" :key="item.erp_product_code" class="catalog-row">
                <td style="text-align: center">
                  <span class="row-num-badge">{{ fmt(item.row_no) }}</span>
                </td>

                <td style="text-align: center">
                  <button
                    v-if="hasCoverImage(item)"
                    type="button"
                    class="product-preview-button"
                    :aria-label="`ดูรูปสินค้า ${item.product_name}`"
                    @click="openGallery(item, 0)"
                  >
                    <img
                      :src="coverImageUrl(item)"
                      :alt="item.product_name"
                      class="product-image"
                      loading="lazy"
                      decoding="async"
                      @error="markImageFailed(coverImageUrl(item))"
                    />
                    <span v-if="imageCount(item) > 1" class="product-image-count">{{ imageCount(item) }} รูป</span>
                  </button>
                  <div
                    v-else-if="hasFallbackImage(item)"
                    class="product-fallback-thumb"
                    :title="item.fallback_label ? `ภาพหมวดหมู่: ${item.fallback_label}` : 'ภาพหมวดหมู่สินค้า'"
                  >
                    <img
                      :src="fallbackImageUrl(item)"
                      :alt="fallbackAlt(item)"
                      class="product-image is-fallback"
                      loading="lazy"
                      decoding="async"
                      @error="markImageFailed(fallbackImageUrl(item))"
                    />
                    <span class="product-image-fallback-badge">หมวดหมู่</span>
                  </div>
                  <div v-else class="product-image-placeholder" aria-label="ไม่มีรูปสินค้า">
                    <svg
                      viewBox="0 0 24 24"
                      width="24"
                      height="24"
                      fill="none"
                      stroke="currentColor"
                      stroke-width="1.6"
                      stroke-linecap="round"
                      stroke-linejoin="round"
                      aria-hidden="true"
                    >
                      <rect x="3" y="4" width="18" height="16" rx="3" />
                      <circle cx="8.5" cy="9.5" r="1.5" />
                      <path d="m21 15-4.5-4.5a1.5 1.5 0 0 0-2.1 0L7 18" />
                    </svg>
                  </div>
                </td>

                <td style="white-space: normal">
                  <div class="prod-name-cell">
                    <strong class="prod-title">{{ item.product_name }}</strong>
                    <div class="prod-meta-tags">
                      <span class="sku-code-chip">{{ item.erp_product_code }}</span>
                      <span v-if="item.category_name" class="tag blue">{{ item.category_name }}</span>
                    </div>
                    <div v-if="(item.extra_units || []).length" class="extra-units-wrap">
                      <span v-for="(eu, i) in item.extra_units" :key="i" class="extra-unit-chip">
                        {{ eu.unit }}: <b>{{ money(eu.price) }} ฿</b>
                      </span>
                    </div>
                  </div>
                </td>

                <!-- ราคาหน่วยใหญ่ + ชื่อหน่วยรวมในช่องเดียว -->
                <td style="text-align: right; white-space: normal">
                  <div v-if="item.large_unit" class="price-block">
                    <div class="price-amount">{{ money(item.large_unit.price) }} <span class="price-cur">฿</span></div>
                    <div class="price-unit-line">
                      <span class="unit-name">/ {{ item.large_unit.unit }}</span>
                      <span
                        v-if="item.large_unit.unit_qty && Number(item.large_unit.unit_qty) > 1"
                        class="unit-qty-chip"
                      >
                        ×{{ fmtQty(item.large_unit.unit_qty) }}
                      </span>
                    </div>
                    <div v-if="(item.large_unit.goods_codes || []).length" class="goods-code-sub">
                      {{ item.large_unit.goods_codes[0] }}
                    </div>
                  </div>
                  <span v-else class="price-empty">—</span>
                </td>

                <!-- ราคาหน่วยย่อย + ชื่อหน่วยรวมในช่องเดียว -->
                <td style="text-align: right; white-space: normal">
                  <div v-if="item.small_unit" class="price-block">
                    <div class="price-amount">{{ money(item.small_unit.price) }} <span class="price-cur">฿</span></div>
                    <div class="price-unit-line">
                      <span class="unit-name">/ {{ item.small_unit.unit }}</span>
                    </div>
                    <div v-if="(item.small_unit.goods_codes || []).length" class="goods-code-sub">
                      {{ item.small_unit.goods_codes[0] }}
                    </div>
                  </div>
                  <span v-else class="price-empty">—</span>
                </td>

                <!-- ปุ่มดูรูป + จัดการรูป -->
                <td style="text-align: center">
                  <div class="row-photo-col">
                    <button
                      v-if="imageCount(item) > 0"
                      type="button"
                      class="btn view-photo-btn"
                      :aria-label="`ดูรูปสินค้า ${item.product_name}`"
                      @click="openGallery(item, 0)"
                    >
                      ดูรูป<span v-if="imageCount(item) > 1" class="view-photo-cnt">({{ imageCount(item) }})</span>
                    </button>
                    <span
                      v-else-if="hasFallbackImage(item)"
                      class="fallback-photo-label"
                      :title="item.fallback_label ? `ภาพหมวดหมู่: ${item.fallback_label}` : 'ภาพหมวดหมู่'"
                    >
                      ภาพหมวดหมู่
                    </span>
                    <span v-else class="no-photo-label">ยังไม่มีรูป</span>

                    <label
                      v-if="canManageImages"
                      class="btn light mini upload-trigger"
                      :class="{ 'is-disabled': uploadingCode === item.erp_product_code || imageCount(item) >= 6 }"
                    >
                      {{
                        uploadingCode === item.erp_product_code ? 'กำลังอัปโหลด...' : `+ เพิ่มรูป (${imageCount(item)}/6)`
                      }}
                      <input
                        type="file"
                        multiple
                        accept="image/jpeg,image/png,image/webp"
                        :disabled="uploadingCode === item.erp_product_code || imageCount(item) >= 6"
                        @change="uploadProductImage(item.erp_product_code, $event)"
                      />
                    </label>
                  </div>
                </td>
              </tr>

              <tr v-if="!groupedProducts.length">
                <td colspan="6" class="placeholder">ไม่พบรายการสินค้าที่ตรงกับคำค้นหา</td>
              </tr>
            </tbody>
          </table>
        </div>

        <div v-else class="mob-cards panel-pad">
          <article
            v-for="item in groupedProducts"
            :key="`m-${item.erp_product_code}`"
            class="card mob-card prod-mob-card"
          >
            <div class="prod-mob-head">
              <button
                v-if="hasCoverImage(item)"
                type="button"
                class="product-preview-button mobile"
                :aria-label="`ดูรูปสินค้า ${item.product_name}`"
                @click="openGallery(item, 0)"
              >
                <img
                  :src="coverImageUrl(item)"
                  :alt="item.product_name"
                  class="product-image mob"
                  loading="lazy"
                  decoding="async"
                  @error="markImageFailed(coverImageUrl(item))"
                />
                <span v-if="imageCount(item) > 1" class="product-image-count">{{ imageCount(item) }} รูป</span>
              </button>
              <div
                v-else-if="hasFallbackImage(item)"
                class="product-fallback-thumb mobile"
                :title="item.fallback_label ? `ภาพหมวดหมู่: ${item.fallback_label}` : 'ภาพหมวดหมู่สินค้า'"
              >
                <img
                  :src="fallbackImageUrl(item)"
                  :alt="fallbackAlt(item)"
                  class="product-image mob is-fallback"
                  loading="lazy"
                  decoding="async"
                  @error="markImageFailed(fallbackImageUrl(item))"
                />
                <span class="product-image-fallback-badge">หมวดหมู่</span>
              </div>
              <div v-else class="product-image-placeholder mob" aria-label="ไม่มีรูปสินค้า">
                <svg
                  viewBox="0 0 24 24"
                  width="26"
                  height="26"
                  fill="none"
                  stroke="currentColor"
                  stroke-width="1.6"
                  stroke-linecap="round"
                  stroke-linejoin="round"
                  aria-hidden="true"
                >
                  <rect x="3" y="4" width="18" height="16" rx="3" />
                  <circle cx="8.5" cy="9.5" r="1.5" />
                  <path d="m21 15-4.5-4.5a1.5 1.5 0 0 0-2.1 0L7 18" />
                </svg>
              </div>

              <div class="prod-mob-info">
                <strong class="prod-title mob">{{ item.product_name }}</strong>
                <div class="prod-meta-tags">
                  <span class="row-num-inline">#{{ fmt(item.row_no) }}</span>
                  <span class="sku-code-chip">{{ item.erp_product_code }}</span>
                  <span v-if="item.category_name" class="tag blue">{{ item.category_name }}</span>
                </div>
              </div>
            </div>

            <div
              v-if="item.large_unit || item.small_unit"
              class="prod-mob-prices"
              :class="{ single: !item.large_unit || !item.small_unit }"
            >
              <div v-if="item.large_unit" class="prod-mob-box">
                <div class="mob-box-label">
                  หน่วยใหญ่ · {{ item.large_unit.unit }}
                  <span v-if="item.large_unit.unit_qty && Number(item.large_unit.unit_qty) > 1" class="unit-qty-chip">
                    ×{{ fmtQty(item.large_unit.unit_qty) }}
                  </span>
                </div>
                <div class="mob-price-value">{{ money(item.large_unit.price) }} <span class="price-cur">฿</span></div>
              </div>

              <div v-if="item.small_unit" class="prod-mob-box">
                <div class="mob-box-label">หน่วยย่อย · {{ item.small_unit.unit }}</div>
                <div class="mob-price-value">{{ money(item.small_unit.price) }} <span class="price-cur">฿</span></div>
              </div>
            </div>

            <div v-if="(item.extra_units || []).length" class="extra-units-wrap mob-extra-units">
              <span v-for="(eu, i) in item.extra_units" :key="i" class="extra-unit-chip">
                {{ eu.unit }}: <b>{{ money(eu.price) }} ฿</b>
              </span>
            </div>

            <div v-if="imageCount(item) > 0 || canManageImages" class="prod-mob-actions">
              <button
                v-if="imageCount(item) > 0"
                type="button"
                class="btn view-photo-btn mob-view-btn"
                @click="openGallery(item, 0)"
              >
                <svg
                  viewBox="0 0 24 24"
                  width="16"
                  height="16"
                  fill="none"
                  stroke="currentColor"
                  stroke-width="2"
                  stroke-linecap="round"
                  stroke-linejoin="round"
                  aria-hidden="true"
                >
                  <rect x="3" y="4" width="18" height="16" rx="2.5" />
                  <circle cx="8.5" cy="9.5" r="1.4" />
                  <path d="m21 15-4.5-4.5a1.5 1.5 0 0 0-2.1 0L7 18" />
                </svg>
                <span>ดูรูป{{ imageCount(item) > 1 ? ` (${imageCount(item)} รูป)` : '' }}</span>
              </button>
              <label
                v-if="canManageImages"
                class="btn light mob-upload-btn upload-trigger"
                :class="{ 'is-disabled': uploadingCode === item.erp_product_code || imageCount(item) >= 6 }"
              >
                {{ uploadingCode === item.erp_product_code ? 'กำลังอัปโหลด...' : `+ เพิ่มรูป (${imageCount(item)}/6)` }}
                <input
                  type="file"
                  multiple
                  accept="image/jpeg,image/png,image/webp"
                  :disabled="uploadingCode === item.erp_product_code || imageCount(item) >= 6"
                  @change="uploadProductImage(item.erp_product_code, $event)"
                />
              </label>
            </div>
          </article>

          <div v-if="!groupedProducts.length" class="placeholder">ไม่พบรายการสินค้าที่ตรงกับคำค้นหา</div>
        </div>

        <!-- Pagination Footer -->
        <div v-if="meta.total > 0" class="pager">
          <div class="pager-summary">
            แสดงลำดับ <b>{{ fmt(meta.from) }} – {{ fmt(meta.to) }}</b> จากทั้งหมด <b>{{ fmt(meta.total) }}</b> รายการ
          </div>
          <div class="pager-btns">
            <button type="button" class="btn light" :disabled="page <= 1" @click="page--">← ก่อนหน้า</button>
            <span class="small pager-page-indicator">หน้า {{ meta.current_page }} / {{ meta.last_page }}</span>
            <button type="button" class="btn light" :disabled="page >= meta.last_page" @click="page++">ถัดไป →</button>
          </div>
        </div>
      </template>
    </div>

    <!-- Customer-Facing Product Album Modal (lazy-loads slides 2..6 ONLY when opened) -->
    <Teleport to="body">
      <dialog
        v-if="galleryProduct"
        ref="galleryDialogEl"
        class="product-gallery-dialog"
        :aria-label="`อัลบั้มรูปสินค้า ${galleryProduct.product_name}`"
        @cancel.prevent="closeGallery"
        @click.self="closeGallery"
        @keydown.left.prevent="moveGallery(-1)"
        @keydown.right.prevent="moveGallery(1)"
      >
        <header class="product-gallery-header">
          <div class="gallery-title-block">
            <strong class="gallery-product-title">{{ galleryProduct.product_name }}</strong>
            <div class="gallery-sub-meta">
              <span>รหัส {{ galleryProduct.erp_product_code }}</span>
              <span>·</span>
              <span aria-live="polite">รูปที่ {{ galleryIndex + 1 }} จาก {{ galleryTotalCount }}</span>
            </div>
            <div v-if="galleryProduct.large_unit || galleryProduct.small_unit" class="gallery-price-strip">
              <span v-if="galleryProduct.large_unit" class="gallery-price-badge">
                {{ galleryProduct.large_unit.unit }}:
                <b>{{ money(galleryProduct.large_unit.price) }} ฿</b>
              </span>
              <span v-if="galleryProduct.small_unit" class="gallery-price-badge">
                {{ galleryProduct.small_unit.unit }}:
                <b>{{ money(galleryProduct.small_unit.price) }} ฿</b>
              </span>
            </div>
          </div>
          <button type="button" class="btn light gallery-close-btn" aria-label="ปิดอัลบั้ม" @click="closeGallery">
            ✕ ปิด
          </button>
        </header>

        <div
          class="product-gallery-stage"
          @touchstart.passive="startGalleryTouch"
          @touchmove.passive="moveGalleryTouch"
          @touchend.passive="endGalleryTouch"
          @touchcancel.passive="cancelGalleryTouch"
        >
          <button
            v-if="galleryImages.length > 1"
            type="button"
            class="gallery-arrow prev"
            aria-label="รูปก่อนหน้า"
            @click="moveGallery(-1)"
          >
            <svg
              viewBox="0 0 24 24"
              width="22"
              height="22"
              fill="none"
              stroke="currentColor"
              stroke-width="2.4"
              stroke-linecap="round"
              stroke-linejoin="round"
              aria-hidden="true"
            >
              <path d="m15 18-6-6 6-6" />
            </svg>
          </button>
          <img
            v-if="currentGalleryImage && !failedImages.has(currentGalleryImage.url)"
            :key="currentGalleryImage.url"
            :src="currentGalleryImage.url"
            :alt="`${galleryProduct.product_name} รูปที่ ${galleryIndex + 1}`"
            :style="stageImageStyle"
            decoding="async"
            @error="markImageFailed(currentGalleryImage.url)"
          />
          <div v-else class="gallery-stage-empty" role="status">
            {{ galleryLoading ? 'กำลังโหลดรูปภาพ…' : 'เปิดรูปนี้ไม่สำเร็จ' }}
          </div>
          <button
            v-if="galleryImages.length > 1"
            type="button"
            class="gallery-arrow next"
            aria-label="รูปถัดไป"
            @click="moveGallery(1)"
          >
            <svg
              viewBox="0 0 24 24"
              width="22"
              height="22"
              fill="none"
              stroke="currentColor"
              stroke-width="2.4"
              stroke-linecap="round"
              stroke-linejoin="round"
              aria-hidden="true"
            >
              <path d="m9 18 6-6-6-6" />
            </svg>
          </button>
          <span class="gallery-counter">{{ galleryIndex + 1 }} / {{ galleryTotalCount }}</span>
        </div>

        <div
          v-if="galleryLoading || galleryImages.length > 1"
          ref="galleryThumbsEl"
          class="product-gallery-thumbnails"
          aria-label="เลือกภาพ"
        >
          <button
            v-for="(image, index) in galleryImages"
            :key="image.id ?? image.url"
            type="button"
            :class="{ selected: index === galleryIndex }"
            :aria-label="`ดูรูปที่ ${index + 1}`"
            :aria-pressed="index === galleryIndex"
            @click="galleryIndex = index"
          >
            <img
              v-if="!failedImages.has(image.url)"
              :src="image.url"
              alt=""
              loading="lazy"
              decoding="async"
              @error="markImageFailed(image.url)"
            />
            <span v-else aria-hidden="true">{{ index + 1 }}</span>
          </button>
          <div v-if="galleryLoading" class="gallery-thumb-loading">กำลังโหลดรูปเพิ่มเติม…</div>
        </div>

        <footer v-if="canManageImages" class="product-gallery-footer">
          <label
            class="btn primary upload-trigger"
            :class="{ 'is-disabled': uploadingCode === galleryProduct.erp_product_code || galleryTotalCount >= 6 }"
          >
            {{ uploadingCode === galleryProduct.erp_product_code ? 'กำลังอัปโหลด…' : `เพิ่มภาพ (${galleryTotalCount}/6)` }}
            <input
              type="file"
              multiple
              accept="image/jpeg,image/png,image/webp"
              :disabled="uploadingCode === galleryProduct.erp_product_code || galleryTotalCount >= 6"
              @change="uploadProductImage(galleryProduct.erp_product_code, $event)"
            />
          </label>
          <button
            v-if="galleryImages[galleryIndex]"
            type="button"
            class="btn light danger"
            :disabled="uploadingCode === galleryProduct.erp_product_code || galleryLoading"
            @click="deleteProductImage(galleryProduct.erp_product_code, galleryImages[galleryIndex])"
          >
            ลบภาพนี้
          </button>
        </footer>
      </dialog>
    </Teleport>
  </div>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useQuery, useQueryClient } from '@tanstack/vue-query';
import DocumentHeading from '../components/DocumentHeading.vue';
import SkeletonBlock from '../../../shared/components/SkeletonBlock.vue';
import { crmGet, crmMutate, fmt, me, money } from '../composables/useCrmSession.js';
import { toast } from '../../../shared/composables/useUiStore.js';

const search = ref('');
const appliedSearch = ref('');
const selectedCategory = ref('');
const page = ref(1);
const perPage = ref(50);
const uploadingCode = ref('');
const failedImages = ref(new Set());
const canManageImages = computed(() => me.value?.role === 'admin' || Boolean(me.value?.can_manage_product_images));
const canRequestPrices = computed(() => ['admin', 'manager'].includes(me.value?.role));

// Mount only desktop table OR mobile cards so each product cover <img> mounts once in DOM.
const isMobileViewport = ref(false);
let mobileMediaQuery = null;
function handleViewportChange(event) {
  isMobileViewport.value = event.matches;
}
onMounted(() => {
  if (typeof window === 'undefined' || !window.matchMedia) return;
  mobileMediaQuery = window.matchMedia('(max-width: 1060px)');
  isMobileViewport.value = mobileMediaQuery.matches;
  mobileMediaQuery.addEventListener?.('change', handleViewportChange);
});
onBeforeUnmount(() => {
  mobileMediaQuery?.removeEventListener?.('change', handleViewportChange);
});

const galleryDialogEl = ref(null);
const galleryThumbsEl = ref(null);
const galleryProduct = ref(null);
const galleryImages = ref([]);
const galleryLoading = ref(false);
const galleryIndex = ref(0);
const galleryTouchStart = ref(null);
const galleryDragX = ref(0);
const currentGalleryImage = computed(() => galleryImages.value[galleryIndex.value]);
const stageImageStyle = computed(() =>
  galleryDragX.value !== 0
    ? { transform: `translateX(${galleryDragX.value}px)`, transition: 'none' }
    : { transform: 'translateX(0)', transition: 'transform 0.16s ease' }
);
let galleryOpener = null;
const galleryTotalCount = computed(() =>
  Math.max(galleryImages.value.length, Number(galleryProduct.value?.image_count || 0))
);

const queryClient = useQueryClient();
const requestingPrices = ref(false);
const priceRequestKey = ['crm', 'price-sync-request'];
const activePriceStatuses = ['queued', 'running'];
const { data: priceRequest } = useQuery({
  queryKey: priceRequestKey,
  queryFn: ({ signal }) => crmGet('/price-sync-request', { signal }),
  enabled: canRequestPrices,
  refetchInterval: (query) => (activePriceStatuses.includes(query.state.data?.status) ? 4000 : false),
});
const priceSyncBusy = computed(() => activePriceStatuses.includes(priceRequest.value?.status));
const priceSyncMessage = computed(() => {
  switch (priceRequest.value?.status) {
    case 'queued':
      return 'ส่งคำขอแล้ว รอเครื่องต้นทางรับคำสั่ง';
    case 'running':
      return 'เครื่องต้นทางกำลังอ่านราคาชุด 0 จาก Bplus';
    case 'completed':
      return `อัปเดตสำเร็จ ${fmt(priceRequest.value.rows)} แถวราคา`;
    case 'failed':
      return 'อัปเดตไม่สำเร็จ ราคาชุดล่าสุดยังใช้งานได้';
    case 'expired':
      return 'เครื่องต้นทางยังไม่ตอบกลับ กรุณาลองอีกครั้ง';
    default:
      return '';
  }
});

watch(
  () => priceRequest.value?.status,
  (status, previous) => {
    if (status === 'completed' && previous !== 'completed') {
      queryClient.invalidateQueries({ queryKey: ['crm', 'product-catalog'] });
    }
  }
);

async function requestPrices() {
  requestingPrices.value = true;
  try {
    const result = await crmMutate('/price-sync-request', 'POST');
    queryClient.setQueryData(priceRequestKey, result);
  } catch (error) {
    toast.error('ส่งคำขออัปเดตราคาไม่สำเร็จ', error);
  } finally {
    requestingPrices.value = false;
  }
}

watch(search, (value, _previous, onCleanup) => {
  if (value.trim() === appliedSearch.value) return;
  const timer = setTimeout(() => {
    if (search.value.trim() !== appliedSearch.value) applySearch();
  }, 280);
  onCleanup(() => clearTimeout(timer));
});

const { data, isLoading, isError, isFetching } = useQuery({
  queryKey: computed(() => [
    'crm',
    'product-catalog',
    appliedSearch.value,
    selectedCategory.value,
    page.value,
    perPage.value,
  ]),
  queryFn: ({ signal, queryKey: [, , query, category, pageNumber, pageSize] }) => {
    const params = new URLSearchParams();
    if (query) params.set('q', query);
    if (category) params.set('category', category);
    params.set('page', String(pageNumber));
    params.set('per_page', String(pageSize));
    return crmGet(`/product-catalog?${params.toString()}`, { signal });
  },
  placeholderData: (prev) => prev,
});

const groupedProducts = computed(() => data.value?.grouped_products || []);
const categories = computed(() => data.value?.categories || []);
const summary = computed(() => data.value?.summary || { total_active_skus: 0 });
const meta = computed(
  () =>
    data.value?.meta || {
      current_page: 1,
      last_page: 1,
      per_page: perPage.value,
      total: 0,
      from: 0,
      to: 0,
    }
);

const priceSyncLabel = computed(() =>
  data.value?.price_synced_at
    ? new Date(data.value.price_synced_at).toLocaleString('th-TH', {
        timeZone: 'Asia/Bangkok',
        dateStyle: 'medium',
        timeStyle: 'short',
      })
    : 'ยังไม่มีข้อมูล'
);

function coverImageUrl(item) {
  return item?.image_url || item?.images?.[0]?.url || '';
}

function fallbackImageUrl(item) {
  return item?.fallback_image_url || '';
}

function fallbackAlt(item) {
  if (!item) return '';
  return item.fallback_label ? `${item.product_name} (${item.fallback_label})` : item.product_name;
}

function imageCount(item) {
  return Number(item?.image_count ?? item?.images?.length ?? 0);
}

function hasCoverImage(item) {
  const url = coverImageUrl(item);
  return Boolean(url) && !failedImages.value.has(url);
}

function hasFallbackImage(item) {
  const url = fallbackImageUrl(item);
  return Boolean(url) && !failedImages.value.has(url);
}

function markImageFailed(url) {
  if (!url) return;
  const next = new Set(failedImages.value);
  next.add(url);
  failedImages.value = next;
}

function fmtQty(v) {
  const n = Number(v);
  if (!Number.isFinite(n)) return '';
  return Number.isInteger(n) ? String(n) : n.toFixed(2).replace(/\.?0+$/, '');
}

function applySearch() {
  page.value = 1;
  appliedSearch.value = search.value.trim();
}

function applySearchOnEnter(event) {
  if (!event.isComposing) applySearch();
}

function clearSearchInput() {
  search.value = '';
  applySearch();
}

function resetFilters() {
  search.value = '';
  selectedCategory.value = '';
  applySearch();
}

function scrollActiveThumbIntoView(behavior = 'smooth') {
  nextTick(() => {
    const activeThumb = galleryThumbsEl.value?.querySelector('button.selected');
    activeThumb?.scrollIntoView?.({ behavior, block: 'nearest', inline: 'center' });
  });
}

watch(galleryIndex, () => {
  if (galleryProduct.value) scrollActiveThumbIntoView('smooth');
});

async function openGallery(item, index = 0) {
  const total = imageCount(item);
  if (total <= 0) return;

  galleryOpener = document.activeElement;
  const code = item.erp_product_code;
  const initialImages = item.images?.length
    ? [...item.images]
    : item.image_url
      ? [{ id: null, url: item.image_url }]
      : [];

  galleryProduct.value = item;
  galleryImages.value = initialImages;
  galleryIndex.value = Math.max(0, Math.min(index, Math.max(0, initialImages.length - 1)));
  galleryTouchStart.value = null;
  galleryDragX.value = 0;
  nextTick(() => {
    const dialog = galleryDialogEl.value;
    if (dialog && !dialog.open) dialog.showModal();
    scrollActiveThumbIntoView('auto');
  });

  // Only fetch the remaining album images when this product has > 1 image (or if initial metadata is incomplete).
  if (total <= initialImages.length) {
    galleryLoading.value = false;
    return;
  }

  galleryLoading.value = true;
  try {
    const res = await queryClient.fetchQuery({
      queryKey: ['crm', 'product-gallery', code],
      queryFn: ({ signal }) => crmGet(`/products/${encodeURIComponent(code)}/images`, { signal }),
      staleTime: 5 * 60_000,
    });
    if (galleryProduct.value?.erp_product_code !== code) return;
    const loaded = res?.images || [];
    if (loaded.length) {
      galleryImages.value = loaded;
      galleryIndex.value = Math.max(0, Math.min(galleryIndex.value, loaded.length - 1));
      scrollActiveThumbIntoView('auto');
    }
  } catch (error) {
    if (galleryProduct.value?.erp_product_code === code) {
      toast.error('โหลดรูปในอัลบั้มไม่สำเร็จ', error?.message || '');
    }
  } finally {
    if (galleryProduct.value?.erp_product_code === code) {
      galleryLoading.value = false;
    }
  }
}

function closeGallery() {
  galleryDialogEl.value?.close();
  galleryProduct.value = null;
  galleryImages.value = [];
  galleryLoading.value = false;
  galleryIndex.value = 0;
  galleryTouchStart.value = null;
  galleryDragX.value = 0;
  galleryOpener?.focus?.();
  galleryOpener = null;
}

function moveGallery(direction) {
  const count = galleryImages.value.length;
  if (count < 2) return;
  galleryIndex.value = (galleryIndex.value + direction + count) % count;
}

function startGalleryTouch(event) {
  if (event.touches?.length > 1 || galleryImages.value.length < 2) {
    cancelGalleryTouch();
    return;
  }
  const touch = event.changedTouches?.[0];
  if (!touch) return;
  galleryTouchStart.value = { x: touch.clientX, y: touch.clientY, lockedAxis: null };
  galleryDragX.value = 0;
}

function moveGalleryTouch(event) {
  const start = galleryTouchStart.value;
  if (!start || event.touches?.length > 1) {
    cancelGalleryTouch();
    return;
  }
  const touch = event.changedTouches?.[0];
  if (!touch) return;
  const dx = touch.clientX - start.x;
  const dy = touch.clientY - start.y;
  if (!start.lockedAxis && (Math.abs(dx) > 8 || Math.abs(dy) > 8)) {
    start.lockedAxis = Math.abs(dx) > Math.abs(dy) * 1.15 ? 'x' : 'y';
  }
  if (start.lockedAxis === 'x') {
    galleryDragX.value = Math.max(-90, Math.min(90, dx * 0.45));
  }
}

function endGalleryTouch(event) {
  const start = galleryTouchStart.value;
  const touch = event.changedTouches?.[0];
  galleryTouchStart.value = null;
  galleryDragX.value = 0;
  if (!start || !touch || start.lockedAxis === 'y') return;
  const dx = touch.clientX - start.x;
  const dy = touch.clientY - start.y;
  if (Math.abs(dx) > 40 && Math.abs(dx) > Math.abs(dy) * 1.15) {
    moveGallery(dx < 0 ? 1 : -1);
  }
}

function cancelGalleryTouch() {
  galleryTouchStart.value = null;
  galleryDragX.value = 0;
}

function syncProductGalleryState(erpProductCode, result, { jumpToLast = false } = {}) {
  const allImages = result?.images || [];
  const cover = allImages[0] || null;
  const match = groupedProducts.value.find((item) => item.erp_product_code === erpProductCode);
  if (match) {
    match.images = cover ? [cover] : [];
    match.image_url = result?.image_url ?? cover?.url ?? null;
    match.image_count = Number(result?.image_count ?? allImages.length);
    match.has_real_image = match.image_count > 0;
  }
  queryClient.setQueryData(['crm', 'product-gallery', erpProductCode], {
    ok: true,
    images: allImages,
    image_url: result?.image_url ?? cover?.url ?? null,
    image_count: Number(result?.image_count ?? allImages.length),
  });
  if (galleryProduct.value?.erp_product_code === erpProductCode) {
    galleryProduct.value.image_url = result?.image_url ?? cover?.url ?? null;
    galleryProduct.value.image_count = Number(result?.image_count ?? allImages.length);
    galleryImages.value = allImages;
    if (!allImages.length) {
      closeGallery();
    } else if (jumpToLast) {
      galleryIndex.value = allImages.length - 1;
    } else {
      galleryIndex.value = Math.min(galleryIndex.value, allImages.length - 1);
    }
  }
  queryClient.invalidateQueries({ queryKey: ['crm', 'product-catalog'] });
}

async function uploadProductImage(erpProductCode, event) {
  const input = event?.target;
  const files = Array.from(input?.files || []);
  if (!files.length) return;

  const match = groupedProducts.value.find((item) => item.erp_product_code === erpProductCode);
  const currentCount = Math.max(
    imageCount(match),
    galleryProduct.value?.erp_product_code === erpProductCode ? galleryTotalCount.value : 0
  );
  if (currentCount + files.length > 6) {
    toast.warning(`เลือกได้อีก ${Math.max(0, 6 - currentCount)} รูป`, 'สินค้าแต่ละรายการมีรูปได้สูงสุด 6 รูป');
    input.value = '';
    return;
  }
  if (files.some((file) => file.size > 5 * 1024 * 1024)) {
    toast.error('ไฟล์รูปใหญ่เกินไป', 'กรุณาใช้ไฟล์ขนาดไม่เกิน 5 MB ต่อรูป');
    input.value = '';
    return;
  }

  uploadingCode.value = erpProductCode;
  let completed = 0;
  try {
    let result;
    for (const file of files) {
      const formData = new FormData();
      formData.append('images[]', file);
      result = await crmMutate(`/products/${encodeURIComponent(erpProductCode)}/images`, 'POST', formData);
      completed += 1;
      syncProductGalleryState(erpProductCode, result, { jumpToLast: true });
    }
    toast.success(`เพิ่มรูปในอัลบั้มแล้ว ${completed} รูป (${result.image_count}/6)`);
  } catch (error) {
    toast.error(completed ? `อัปโหลดสำเร็จ ${completed}/${files.length} รูป` : 'อัปโหลดรูปไม่สำเร็จ', error?.message || '');
  } finally {
    uploadingCode.value = '';
    input.value = '';
  }
}

async function deleteProductImage(erpProductCode, image) {
  if (!image) return;
  uploadingCode.value = erpProductCode;
  try {
    const result = image.id
      ? await crmMutate(`/products/${encodeURIComponent(erpProductCode)}/images/${image.id}`, 'DELETE')
      : await crmMutate(`/products/${encodeURIComponent(erpProductCode)}/image`, 'DELETE');
    syncProductGalleryState(erpProductCode, result);
    toast.success('ลบรูปจากอัลบั้มแล้ว');
  } catch (error) {
    toast.error('ลบรูปไม่สำเร็จ', error?.message || '');
  } finally {
    uploadingCode.value = '';
  }
}
</script>

<style scoped>
.catalog-page,
.product-gallery-dialog {
  --catalog-ink: #111827;
  --catalog-line: #d1d5db;
  --catalog-paper: #fff;
  --catalog-tint: #f1f5f9;
  --catalog-accent: #0369a1;
  color: var(--catalog-ink);
  font-family: Sarabun, 'Noto Sans Thai', Tahoma, sans-serif;
}

.catalog-page :is(button, input, select),
.product-gallery-dialog button {
  font-family: inherit;
}

.catalog-page {
  max-width: 1440px;
  margin-inline: auto;
}

.catalog-facts {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  margin: 0 0 12px;
  border: 1px solid var(--catalog-ink);
  border-radius: 6px;
  background: var(--catalog-tint);
}

.catalog-facts > div {
  display: grid;
  align-content: center;
  gap: 4px;
  padding: 12px;
}

.catalog-facts > div + div {
  border-left: 1px solid var(--catalog-line);
}

.catalog-facts dt {
  color: #4b5563;
  font-size: 0.8rem;
}

.catalog-facts dd {
  margin: 0;
  font-size: 0.94rem;
  font-weight: 700;
  font-variant-numeric: tabular-nums;
}

.price-sync-note {
  align-self: center;
  color: #fff;
}

.catalog-filter-bar {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
  padding: 10px 12px;
  border: 1px solid var(--catalog-line);
  border-radius: 6px;
  background: var(--catalog-paper);
  box-shadow: none;
}

.catalog-filter-bar :is(input, select) {
  min-height: 44px;
  border-color: var(--catalog-line);
  border-radius: 6px;
  background: var(--catalog-paper);
  color: var(--catalog-ink);
}

.catalog-search-box {
  flex: 1 1 240px;
  min-width: 0;
  width: 100%;
}

.catalog-search-box input {
  width: 100%;
  padding-right: 40px;
}

.catalog-search-box input::-webkit-search-cancel-button {
  -webkit-appearance: none;
  appearance: none;
}

.catalog-results-status {
  margin: 0;
  padding: 6px 14px;
  background: #eff8ff;
  color: #075985;
  font-size: 0.82rem;
}

.catalog-table-card {
  overflow: hidden;
  border: 1px solid var(--catalog-ink);
  border-radius: 6px;
  box-shadow: none;
}

.catalog-table th {
  position: sticky;
  top: 0;
  z-index: 2;
  padding-inline: 10px;
  border-bottom-color: var(--catalog-ink);
  background: var(--catalog-tint);
  color: var(--catalog-ink);
  font-size: 0.86rem;
  font-weight: 700;
}

.catalog-row td {
  padding: 12px 10px;
  border-bottom-color: var(--catalog-line);
  vertical-align: middle;
}

.catalog-table :is(th, td) + :is(th, td) {
  border-left: 1px solid var(--catalog-line);
}

.catalog-page .pager {
  margin: 0;
  border: 0;
  background: var(--catalog-ink);
  color: #fff;
  font-variant-numeric: tabular-nums;
}

.catalog-page .pager .btn {
  border-radius: 6px;
}

.pager-page-indicator {
  font-weight: 700;
  padding: 0 6px;
  white-space: nowrap;
}

.row-num-badge {
  display: inline-grid;
  place-items: center;
  min-width: 30px;
  height: 26px;
  padding: 0 8px;
  border-radius: 4px;
  background: var(--catalog-tint);
  color: #475569;
  font-size: 12px;
  font-weight: 700;
}

.row-num-inline {
  font-size: 12px;
  font-weight: 700;
  color: #64748b;
  font-variant-numeric: tabular-nums;
}

.product-image,
.product-image-placeholder {
  width: 68px;
  height: 68px;
  border-radius: 6px;
}

.product-image {
  display: block;
  margin: 0 auto;
  aspect-ratio: 1 / 1;
  object-fit: cover;
  background: #fff;
  border: 1px solid #cbd5e1;
}

.product-preview-button {
  position: relative;
  display: block;
  width: 70px;
  margin: 0 auto;
  padding: 0;
  border: 0;
  border-radius: 6px;
  background: transparent;
  cursor: zoom-in;
  transition: transform 0.14s ease;
}

.product-preview-button:active {
  transform: scale(0.96);
}

.product-preview-button.mobile {
  width: 76px;
  flex: 0 0 76px;
  margin: 0;
}

.product-fallback-thumb {
  position: relative;
  display: block;
  width: 68px;
  height: 68px;
  margin: 0 auto;
  border-radius: 6px;
}

.product-fallback-thumb.mobile {
  width: 76px;
  height: 76px;
  flex: 0 0 76px;
  margin: 0;
}

.product-image.is-fallback {
  border-color: #dbe4ef;
}

.product-image-fallback-badge {
  position: absolute;
  right: 3px;
  bottom: 3px;
  padding: 1px 5px;
  border: 1px solid rgb(255 255 255 / 55%);
  border-radius: 4px;
  background: rgb(15 23 42 / 78%);
  color: #f8fafc;
  font-size: 9.5px;
  font-weight: 700;
  line-height: 1.25;
  white-space: nowrap;
  pointer-events: none;
  box-shadow: 0 1px 4px rgb(15 23 42 / 24%);
}

.product-image-count {
  position: absolute;
  right: 4px;
  bottom: 4px;
  padding: 2px 6px;
  border: 1px solid rgb(255 255 255 / 45%);
  border-radius: 999px;
  background: rgb(15 23 42 / 84%);
  color: #fff;
  font-size: 10.5px;
  font-weight: 800;
  line-height: 1.2;
  white-space: nowrap;
  pointer-events: none;
  box-shadow: 0 2px 6px rgb(15 23 42 / 28%);
}

.product-image-placeholder {
  display: inline-grid;
  place-items: center;
  margin: 0 auto;
  background: #f8fafc;
  color: #94a3b8;
  border: 1px dashed #cbd5e1;
}

.product-image.mob,
.product-image-placeholder.mob {
  width: 76px;
  height: 76px;
  margin: 0;
  flex: 0 0 76px;
}

/* Readable Product Name & Metadata */
.prod-name-cell {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.prod-title {
  font-size: 16px;
  font-weight: 700;
  color: var(--catalog-ink);
  line-height: 1.45;
  overflow-wrap: anywhere;
}

.prod-title.mob {
  display: block;
  font-size: clamp(15.5px, 4.1vw, 16.5px);
  line-height: 1.38;
}

.prod-meta-tags {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}

.prod-mob-info .prod-meta-tags {
  margin-top: 6px;
}

.sku-code-chip {
  display: inline-flex;
  align-items: center;
  font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
  font-size: 12px;
  font-weight: 600;
  line-height: 1.45;
  color: #475569;
  background: #f1f5f9;
  border: 1px solid #e2e8f0;
  border-radius: 6px;
  padding: 2px 7px;
}

.extra-units-wrap {
  display: flex;
  flex-wrap: wrap;
  gap: 5px;
  margin-top: 2px;
}

.mob-extra-units {
  margin-top: 0;
}

.extra-unit-chip {
  font-size: 12px;
  color: #334155;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 999px;
  padding: 2px 9px;
}

/* Unified, High-Contrast Price Blocks (Desktop) */
.price-block {
  display: inline-flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 4px;
}

.price-amount {
  font-size: 18px;
  font-weight: 800;
  line-height: 1.15;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
  color: var(--catalog-ink);
}

.price-cur {
  font-size: 13px;
  font-weight: 700;
  opacity: 0.85;
}

.price-unit-line {
  display: inline-flex;
  align-items: center;
  justify-content: flex-end;
  gap: 5px;
  flex-wrap: wrap;
}

.unit-name {
  color: #4b5563;
  font-size: 13px;
  font-weight: 700;
}

.unit-qty-chip {
  font-size: 11px;
  font-weight: 800;
  color: #374151;
  background: #e2e8f0;
  border-radius: 4px;
  padding: 1px 6px;
}

.goods-code-sub {
  font-size: 11px;
  color: #64748b;
  font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
}

.price-empty {
  color: #cbd5e1;
  font-weight: 600;
}

/* Dedicated View Photo Action Column */
.row-photo-col {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 6px;
}

.catalog-page .view-photo-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 6px;
  min-height: 36px;
  padding: 6px 13px;
  border-radius: 6px;
  border: 1px solid var(--catalog-accent);
  background: var(--catalog-paper);
  color: var(--catalog-accent);
  font-size: 13.5px;
  font-weight: 700;
  white-space: nowrap;
  cursor: pointer;
}

.catalog-page .view-photo-btn:hover:not(:disabled) {
  background: #e0f2fe;
  border-color: var(--catalog-accent);
  color: #0c4a6e;
}

.view-photo-cnt {
  font-weight: 800;
  opacity: 0.9;
}

.fallback-photo-label {
  display: inline-block;
  padding: 2px 8px;
  border-radius: 999px;
  background: #f1f5f9;
  border: 1px solid #e2e8f0;
  color: #475569;
  font-size: 11.5px;
  font-weight: 600;
  white-space: nowrap;
}

.no-photo-label {
  font-size: 12px;
  color: #64748b;
}

.upload-trigger input {
  display: none;
}

.upload-trigger.is-disabled {
  opacity: 0.58;
  cursor: not-allowed;
  pointer-events: none;
}

.btn.mini {
  min-height: 26px;
  height: 26px;
  padding: 3px 8px;
  font-size: 11.5px;
  line-height: 1;
  cursor: pointer;
}

.btn.danger {
  color: #dc2626;
  border-color: #fecaca;
  background: #fff7f7;
}

/* Mobile Card Layout */
.catalog-page .mob-cards {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 12px;
  padding: 12px;
  background: var(--catalog-tint);
}

.mob-cards .placeholder {
  grid-column: 1 / -1;
}

.prod-mob-card {
  display: flex;
  flex-direction: column;
  gap: 11px;
  margin: 0;
  padding: 14px;
  border: 1px solid #94a3b8;
  border-radius: 6px;
  background: var(--catalog-paper);
  box-shadow: 0 1px 2px rgb(15 23 42 / 5%);
}

.prod-mob-card:active {
  transform: none;
}

.prod-mob-head {
  display: flex;
  align-items: flex-start;
  gap: 12px;
}

.prod-mob-info {
  flex: 1;
  min-width: 0;
}

.prod-mob-prices {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  border: 1px solid var(--catalog-line);
  border-radius: 6px;
  background: var(--catalog-tint);
}

.prod-mob-prices.single {
  grid-template-columns: 1fr;
}

.prod-mob-box {
  padding: 10px 12px;
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  gap: 4px;
  min-width: 0;
}

.prod-mob-box + .prod-mob-box {
  border-left: 1px solid var(--catalog-line);
}

.mob-box-label {
  display: flex;
  align-items: center;
  gap: 5px;
  flex-wrap: wrap;
  font-size: 12.5px;
  font-weight: 700;
  color: #4b5563;
  overflow-wrap: anywhere;
}

.mob-price-value {
  font-size: clamp(17px, 4.6vw, 20px);
  font-weight: 800;
  line-height: 1.15;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.prod-mob-actions {
  display: flex;
  align-items: stretch;
  gap: 8px;
  flex-wrap: wrap;
  margin-top: auto;
  padding-top: 2px;
}

.mob-view-btn {
  flex: 1 1 130px;
  min-height: 44px;
  font-size: 14px;
}

.mob-upload-btn {
  flex: 1 1 130px;
  min-height: 44px;
  padding: 6px 12px;
  font-size: 13.5px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  cursor: pointer;
}

/* Gallery Modal */
.product-gallery-dialog::backdrop {
  background: rgb(7 16 32 / 86%);
  backdrop-filter: blur(4px);
}

:global(body:has(.product-gallery-dialog[open])) {
  overflow: hidden;
}

.product-gallery-dialog {
  flex-direction: column;
  width: min(920px, calc(100% - 32px));
  max-height: min(92dvh, 920px);
  padding: 0;
  overflow: auto;
  overscroll-behavior: contain;
  border: 1px solid var(--catalog-ink);
  border-radius: 6px;
  background: var(--catalog-paper);
  box-shadow: 0 28px 90px rgb(0 0 0 / 42%);
}

.product-gallery-dialog[open] {
  display: flex;
}

.product-gallery-header,
.product-gallery-footer {
  display: flex;
  flex: none;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 14px 18px;
}

.product-gallery-header {
  position: sticky;
  top: 0;
  z-index: 4;
  align-items: flex-start;
  background: var(--catalog-paper);
  border-bottom: 1px solid var(--catalog-ink);
}

.gallery-title-block {
  display: flex;
  flex: 1 1 auto;
  flex-direction: column;
  gap: 4px;
  min-width: 0;
}

.gallery-product-title {
  font-size: clamp(1rem, 3.8vw, 1.25rem);
  font-weight: 700;
  color: #0f172a;
  line-height: 1.35;
  overflow-wrap: anywhere;
}

.gallery-sub-meta {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 4px 6px;
  font-size: 12.5px;
  color: #64748b;
}

.gallery-price-strip {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
  margin-top: 4px;
}

.gallery-price-badge {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 4px 10px;
  border: 1px solid var(--catalog-line);
  border-radius: 4px;
  background: var(--catalog-tint);
  color: var(--catalog-ink);
  font-size: 13.5px;
  font-variant-numeric: tabular-nums;
}

.gallery-close-btn {
  flex: 0 0 auto;
  min-height: 44px;
  min-width: 72px;
  padding: 8px 14px;
  white-space: nowrap;
}

.product-gallery-stage {
  position: relative;
  display: grid;
  place-items: center;
  min-height: 200px;
  flex: 1 1 min(62dvh, 660px);
  overflow: hidden;
  background: var(--catalog-ink);
  touch-action: pan-y;
  user-select: none;
}

.product-gallery-stage > img {
  position: absolute;
  inset: 0;
  display: block;
  width: 100%;
  height: 100%;
  padding: 10px;
  box-sizing: border-box;
  object-fit: contain;
  will-change: transform;
}

.gallery-stage-empty {
  padding: 20px;
  text-align: center;
  color: #cbd5e1;
  font-size: 14px;
}

.gallery-arrow {
  position: absolute;
  z-index: 2;
  top: 50%;
  display: grid;
  width: 48px;
  height: 48px;
  padding: 0;
  place-items: center;
  transform: translateY(-50%);
  border: 1px solid rgb(255 255 255 / 26%);
  border-radius: 50%;
  background: rgb(15 23 42 / 68%);
  color: #fff;
  cursor: pointer;
  transition:
    background-color 0.14s ease,
    transform 0.12s ease;
}

.gallery-arrow:hover {
  background: rgb(15 23 42 / 86%);
}

.gallery-arrow:active {
  transform: translateY(-50%) scale(0.94);
}

.gallery-arrow:focus-visible {
  outline: 2px solid #7dd3fc;
  outline-offset: 2px;
}

.gallery-arrow.prev {
  left: 14px;
}

.gallery-arrow.next {
  right: 14px;
}

.gallery-counter {
  position: absolute;
  right: 14px;
  bottom: 14px;
  padding: 5px 11px;
  border-radius: 999px;
  background: rgb(15 23 42 / 80%);
  color: #fff;
  font-size: 12.5px;
  font-weight: 700;
  font-variant-numeric: tabular-nums;
  pointer-events: none;
}

.product-gallery-thumbnails {
  display: flex;
  flex: none;
  align-items: center;
  gap: 8px;
  overflow-x: auto;
  scroll-snap-type: x proximity;
  -webkit-overflow-scrolling: touch;
  overscroll-behavior-x: contain;
  scrollbar-width: thin;
  padding: 12px 16px;
}

.product-gallery-thumbnails button {
  flex: 0 0 64px;
  width: 64px;
  height: 64px;
  padding: 2px;
  overflow: hidden;
  scroll-snap-align: center;
  border: 2px solid transparent;
  border-radius: 6px;
  background: #f1f5f9;
  opacity: 0.65;
  cursor: pointer;
  transition:
    opacity 0.15s ease,
    border-color 0.15s ease,
    box-shadow 0.15s ease;
}

.product-gallery-thumbnails button.selected {
  opacity: 1;
  border-color: #0284c7;
  box-shadow: 0 0 0 2px #bae6fd;
}

.product-gallery-thumbnails img {
  width: 100%;
  height: 100%;
  object-fit: cover;
  border-radius: 3px;
}

.gallery-thumb-loading {
  font-size: 12.5px;
  color: #64748b;
  padding: 0 8px;
  white-space: nowrap;
}

.product-gallery-footer {
  justify-content: flex-end;
  border-top: 1px solid #e2e8f0;
}

.product-gallery-footer label {
  cursor: pointer;
}

@media (min-width: 700px) {
  .catalog-page .mob-cards {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 800px) {
  .catalog-filter-bar {
    margin-bottom: 12px;
    padding: 10px;
    gap: 8px;
  }

  .catalog-filter-bar .catalog-per-page-select {
    flex: 1 1 150px;
    width: auto;
  }

  .catalog-filter-bar .catalog-reset-btn {
    flex: 0 0 auto;
    min-height: 44px;
    padding: 8px 14px;
  }
}

@media (max-width: 800px), (max-height: 500px) {
  .product-gallery-dialog {
    width: 100%;
    max-width: 100%;
    height: 100vh;
    height: 100dvh;
    max-height: 100vh;
    max-height: 100dvh;
    margin: 0;
    inset: 0;
    border: 0;
    border-radius: 0;
  }

  .product-gallery-header {
    padding: max(10px, env(safe-area-inset-top)) max(14px, env(safe-area-inset-right)) 10px
      max(14px, env(safe-area-inset-left));
  }

  .product-gallery-stage {
    flex: 1 1 0;
    min-height: min(240px, 44dvh);
  }

  .product-gallery-stage > img {
    padding: 8px;
  }

  .gallery-arrow {
    width: 44px;
    height: 44px;
    background: rgb(15 23 42 / 52%);
    border-color: rgb(255 255 255 / 22%);
    backdrop-filter: blur(4px);
  }

  .gallery-arrow.prev {
    left: max(8px, env(safe-area-inset-left));
  }

  .gallery-arrow.next {
    right: max(8px, env(safe-area-inset-right));
  }

  .gallery-counter {
    right: max(10px, env(safe-area-inset-right));
    bottom: 10px;
    padding: 4px 10px;
    font-size: 12px;
  }

  .product-gallery-stage:last-child .gallery-counter {
    bottom: max(12px, calc(8px + env(safe-area-inset-bottom)));
  }

  .product-gallery-thumbnails {
    padding: 10px max(14px, env(safe-area-inset-right)) 10px max(14px, env(safe-area-inset-left));
    scrollbar-width: none;
  }

  .product-gallery-thumbnails::-webkit-scrollbar {
    display: none;
  }

  .product-gallery-thumbnails:last-child {
    padding-bottom: max(10px, env(safe-area-inset-bottom));
  }

  .product-gallery-footer {
    padding: 10px max(14px, env(safe-area-inset-right)) max(10px, env(safe-area-inset-bottom))
      max(14px, env(safe-area-inset-left));
    gap: 8px;
  }
}

@media (max-width: 640px) {
  .catalog-facts {
    grid-template-columns: minmax(0, 1fr);
  }

  .catalog-facts > div {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 10px;
    padding: 8px 12px;
  }

  .catalog-facts > div + div {
    border-left: 0;
    border-top: 1px solid var(--catalog-line);
  }

  .catalog-facts dt {
    flex-shrink: 0;
  }

  .catalog-facts dd {
    text-align: right;
    min-width: 0;
    overflow-wrap: anywhere;
  }

  .gallery-product-title {
    font-size: 1rem;
    line-height: 1.35;
    display: -webkit-box;
    -webkit-line-clamp: 3;
    -webkit-box-orient: vertical;
    overflow: hidden;
  }

  .gallery-sub-meta {
    font-size: 12px;
  }

  .gallery-price-strip {
    gap: 6px;
    margin-top: 4px;
  }

  .gallery-price-badge {
    padding: 3px 8px;
    font-size: 12.5px;
  }

  .product-gallery-thumbnails button {
    flex: 0 0 58px;
    width: 58px;
    height: 58px;
  }

  .product-gallery-footer > :is(.btn, label, button) {
    flex: 1 1 0;
    min-height: 44px;
  }
}

@media (max-width: 520px) {
  .catalog-page .pager-summary {
    text-align: center;
  }

  .catalog-page .pager-page-indicator {
    padding: 0 4px;
  }

  .catalog-page .pager-btns > .btn {
    min-height: 44px;
  }
}

@media (max-width: 480px) {
  .catalog-page .mob-cards {
    padding: 10px;
    gap: 10px;
  }

  .prod-mob-card {
    padding: 12px;
    gap: 10px;
  }

  .prod-mob-box {
    padding: 9px 11px;
  }
}

@media (max-width: 430px) {
  .product-preview-button.mobile,
  .product-fallback-thumb.mobile,
  .product-image.mob,
  .product-image-placeholder.mob {
    width: 72px;
    height: 72px;
    flex-basis: 72px;
  }
}

@media (max-width: 359px) {
  .product-preview-button.mobile,
  .product-fallback-thumb.mobile,
  .product-image.mob,
  .product-image-placeholder.mob {
    width: 64px;
    height: 64px;
    flex-basis: 64px;
  }
}

@media (max-width: 339px) {
  .prod-mob-prices {
    grid-template-columns: 1fr;
  }

  .prod-mob-box + .prod-mob-box {
    border-left: 0;
    border-top: 1px solid var(--catalog-line);
  }
}
</style>
