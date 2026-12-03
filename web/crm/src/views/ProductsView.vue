<template>
  <div class="catalog-page">
    <PageHeader
      class="desktop-only"
      title="สินค้าและราคา (เฉพาะสินค้าที่เปิดใช้งาน)"
      subtitle="ราคาปกติ Bplus ชุด 0 แยกหน่วยใหญ่-หน่วยย่อย พร้อมราคาครบในแถวเดียว ตัดสินค้าที่ปิดใช้งานออกแล้ว"
    >
      <template #primary>
        <div class="catalog-total-pill">
          📦 ยอดรวมสินค้าทั้งหมด:
          <strong>{{ fmt(summary.total_active_skus) }} รายการ</strong>
        </div>
      </template>
    </PageHeader>

    <!-- Mobile Compact Summary Strip (Matches Mockup) -->
    <div class="mob-only mob-prod-banner">
      <span>📦 ราคาชุด 0 · เปิดใช้งาน</span>
      <strong>{{ fmt(summary.total_matched_skus) }} / {{ fmt(summary.total_active_skus) }} รายการ</strong>
      <small>อัปเดตล่าสุด {{ priceSyncLabel }}</small>
    </div>

    <div v-if="canRequestPrices" class="card price-sync-actions">
      <button class="btn primary" type="button" :disabled="requestingPrices || priceSyncBusy" @click="requestPrices">
        {{ requestingPrices ? 'กำลังส่งคำขอ…' : priceSyncBusy ? 'กำลังอัปเดตราคา…' : 'ดึงราคาล่าสุดจาก Bplus' }}
      </button>
      <small v-if="priceSyncMessage" class="muted" role="status">{{ priceSyncMessage }}</small>
    </div>

    <!-- Summary KPI Strip (Desktop only) -->
    <div class="kpis desktop-only">
      <div class="card kpi">
        <div class="kpi-top">
          <div class="kpi-icon">📦</div>
          <span class="tag green">เปิดใช้งานเท่านั้น</span>
        </div>
        <div class="kpi-label">ยอดรวมสินค้าทั้งหมด</div>
        <div class="kpi-value">{{ fmt(summary.total_active_skus) }} <span class="kpi-unit">รายการ</span></div>
        <div class="kpi-foot">คัดกรองเฉพาะ SKU &amp; รหัสขายที่เปิดใช้งานใน Bplus</div>
      </div>

      <div class="card kpi">
        <div class="kpi-top">
          <div class="kpi-icon green">📐</div>
          <span class="tag blue">ครบ 2 หน่วย</span>
        </div>
        <div class="kpi-label">มีทั้งหน่วยใหญ่ &amp; หน่วยย่อย</div>
        <div class="kpi-value">{{ fmt(summary.multi_unit_skus) }} <span class="kpi-unit">รายการ</span></div>
        <div class="kpi-foot">รวมรหัสราคา/หน่วยทั้งหมด {{ fmt(summary.total_price_rows) }} หน่วย</div>
      </div>

      <div class="card kpi">
        <div class="kpi-top">
          <div class="kpi-icon orange">🔍</div>
          <span class="tag orange">ผลลัพธ์</span>
        </div>
        <div class="kpi-label">ตรงตามเงื่อนไขค้นหา</div>
        <div class="kpi-value">{{ fmt(summary.total_matched_skus) }} <span class="kpi-unit">รายการ</span></div>
        <div class="kpi-foot">
          แสดงลำดับ {{ fmt(meta.from) }} – {{ fmt(meta.to) }} (หน้า {{ meta.current_page }}/{{ meta.last_page }})
        </div>
      </div>

      <div class="card kpi">
        <div class="kpi-top">
          <div class="kpi-icon purple">🏷️</div>
          <span class="tag blue">ชุดราคา 0</span>
        </div>
        <div class="kpi-label">อัปเดตราคา Bplus ล่าสุด</div>
        <div class="kpi-value" style="font-size: 17px; line-height: 1.45; margin-top: 4px">{{ priceSyncLabel }}</div>
        <div class="kpi-foot">ราคาปกติตามรหัสขายและหน่วยนับ</div>
      </div>
    </div>

    <!-- Search & Filter Bar -->
    <div class="head-filter catalog-filter-bar">
      <div class="catalog-search-box">
        <input
          id="product-search"
          v-model="search"
          type="search"
          placeholder="ค้นหาชื่อสินค้า, รหัส SKU, บาร์โค้ดขาย หรือชื่อหน่วย..."
          @input="onFilterChanged"
        />
      </div>

      <select v-model="selectedCategory" aria-label="กรองตามหมวดหมู่สินค้า" @change="onFilterChanged">
        <option value="">ทุกหมวดสินค้า ({{ fmt(summary.total_active_skus) }})</option>
        <option v-for="cat in categories" :key="cat.name" :value="cat.name">
          {{ cat.name }} ({{ fmt(cat.count) }})
        </option>
      </select>

      <select v-model.number="perPage" aria-label="จำนวนรายการต่อหน้า" @change="page = 1">
        <option :value="50">50 รายการ / หน้า</option>
        <option :value="100">100 รายการ / หน้า</option>
        <option :value="200">200 รายการ / หน้า</option>
      </select>

      <button v-if="search || selectedCategory" type="button" class="btn light" @click="resetFilters">ล้างตัวกรอง</button>
    </div>

    <!-- Main Product Catalog Table -->
    <div class="card catalog-table-card">
      <SkeletonBlock v-if="isLoading && !groupedProducts.length" variant="table" :rows="8" />
      <div v-else-if="isError" class="panel-pad">
        <div class="error" style="margin-bottom: 0">โหลดข้อมูลสินค้าและราคาไม่สำเร็จ กรุณาลองใหม่อีกครั้ง</div>
      </div>

      <template v-else>
        <!-- Desktop Table -->
        <div class="table-wrap desktop-table-only">
          <table class="table catalog-table">
            <thead>
              <tr>
                <th style="width: 66px; text-align: center">ลำดับ</th>
                <th style="width: 82px; text-align: center">รูปสินค้า</th>
                <th style="min-width: 270px">ชื่อสินค้า</th>
                <th style="min-width: 130px">ชื่อหน่วย</th>
                <th style="min-width: 135px">หน่วยใหญ่</th>
                <th style="min-width: 130px; text-align: right">ราคาหน่วยใหญ่</th>
                <th style="min-width: 135px">หน่วยย่อย</th>
                <th style="min-width: 130px; text-align: right">ราคาหน่วยย่อย</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="item in groupedProducts" :key="item.erp_product_code">
                <td style="text-align: center">
                  <span class="row-num-badge">{{ fmt(item.row_no) }}</span>
                </td>

                <td style="text-align: center">
                  <button
                    v-if="item.images?.length && !failedImages.has(item.images[0].url)"
                    type="button"
                    class="product-preview-button"
                    :aria-label="`เปิดอัลบั้มรูป ${item.product_name}`"
                    @click="openGallery(item, 0)"
                  >
                    <img :src="item.images[0].url" :alt="item.product_name" class="product-image" loading="lazy" @error="failedImages.add(item.images[0].url)" />
                    <span class="product-image-count">{{ item.images.length }}/6</span>
                  </button>
                  <div v-else class="product-image-placeholder" aria-label="ไม่มีรูปสินค้า">📦</div>
                  <div v-if="canManageImages" class="product-image-actions">
                    <label class="btn light mini">
                      {{ uploadingCode === item.erp_product_code ? 'กำลังอัปโหลด...' : `เพิ่มรูป ${item.images?.length || 0}/6` }}
                      <input
                        type="file"
                        multiple
                        accept="image/jpeg,image/png,image/webp"
                        :disabled="uploadingCode === item.erp_product_code || (item.images?.length || 0) >= 6"
                        @change="uploadProductImage(item.erp_product_code, $event)"
                      />
                    </label>
                  </div>
                </td>

                <td style="white-space: normal">
                  <div class="prod-name-cell">
                    <strong class="prod-title">{{ item.product_name }}</strong>
                    <div class="prod-meta-tags">
                      <span class="tag gray">{{ item.erp_product_code }}</span>
                      <span v-if="item.category_name" class="tag blue">{{ item.category_name }}</span>
                    </div>
                  </div>
                </td>

                <td style="white-space: normal">
                  <div class="unit-summary-text">{{ item.unit_summary || '—' }}</div>
                  <div v-if="(item.extra_units || []).length" class="extra-units-wrap">
                    <span v-for="(eu, i) in item.extra_units" :key="i" class="extra-unit-chip">
                      {{ eu.unit }}: {{ money(eu.price) }} ฿
                    </span>
                  </div>
                </td>

                <!-- หน่วยใหญ่ -->
                <td style="white-space: normal">
                  <template v-if="item.large_unit">
                    <div class="unit-cell">
                      <span class="unit-name large">{{ item.large_unit.unit }}</span>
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
                  </template>
                  <span v-else class="muted">—</span>
                </td>

                <!-- ราคาหน่วยใหญ่ -->
                <td style="text-align: right">
                  <template v-if="item.large_unit">
                    <span class="price-pill large"> {{ money(item.large_unit.price) }} ฿ </span>
                  </template>
                  <span v-else class="muted">—</span>
                </td>

                <!-- หน่วยย่อย -->
                <td style="white-space: normal">
                  <template v-if="item.small_unit">
                    <div class="unit-cell">
                      <span class="unit-name small-u">{{ item.small_unit.unit }}</span>
                    </div>
                    <div v-if="(item.small_unit.goods_codes || []).length" class="goods-code-sub">
                      {{ item.small_unit.goods_codes[0] }}
                    </div>
                  </template>
                  <span v-else class="muted">—</span>
                </td>

                <!-- ราคาหน่วยย่อย -->
                <td style="text-align: right">
                  <template v-if="item.small_unit">
                    <span class="price-pill small-u"> {{ money(item.small_unit.price) }} ฿ </span>
                  </template>
                  <span v-else class="muted">—</span>
                </td>
              </tr>

              <tr v-if="!groupedProducts.length">
                <td colspan="8" class="placeholder">ไม่พบรายการสินค้าที่ตรงกับคำค้นหา</td>
              </tr>
            </tbody>
          </table>
        </div>

        <!-- Mobile Card List -->
        <div class="mob-cards panel-pad">
          <article
            v-for="item in groupedProducts"
            :key="`m-${item.erp_product_code}`"
            class="card mob-card prod-mob-card"
          >
            <div class="prod-mob-head">
              <span class="row-num-badge">{{ fmt(item.row_no) }}</span>
              <button
                v-if="item.images?.length && !failedImages.has(item.images[0].url)"
                type="button"
                class="product-preview-button mobile"
                :aria-label="`เปิดอัลบั้มรูป ${item.product_name}`"
                @click="openGallery(item, 0)"
              >
                <img :src="item.images[0].url" :alt="item.product_name" class="product-image mob" loading="lazy" @error="failedImages.add(item.images[0].url)" />
                <span class="product-image-count">{{ item.images.length }}/6</span>
              </button>
              <div v-else class="product-image-placeholder mob" aria-label="ไม่มีรูปสินค้า">📦</div>
              <div v-if="canManageImages" class="mob-image-actions">
                <label class="btn light mini">
                  {{ item.images?.length || 0 }}/6 รูป+
                  <input
                    type="file"
                    multiple
                    accept="image/jpeg,image/png,image/webp"
                    :disabled="uploadingCode === item.erp_product_code || (item.images?.length || 0) >= 6"
                    @change="uploadProductImage(item.erp_product_code, $event)"
                  />
                </label>
              </div>
              <div style="flex: 1; min-width: 0">
                <strong class="prod-title">{{ item.product_name }}</strong>
                <div class="prod-meta-tags" style="margin-top: 4px">
                  <span class="tag gray">{{ item.erp_product_code }}</span>
                  <span v-if="item.category_name" class="tag blue">{{ item.category_name }}</span>
                  <span class="tag gray">หน่วย: {{ item.unit_summary }}</span>
                </div>
              </div>
            </div>

            <div class="prod-mob-prices">
              <div class="prod-mob-box large-box">
                <div class="small muted">หน่วยใหญ่</div>
                <template v-if="item.large_unit">
                  <strong>{{ item.large_unit.unit }}</strong>
                  <div class="price-pill large" style="margin-top: 4px; display: inline-block">
                    {{ money(item.large_unit.price) }} ฿
                  </div>
                </template>
                <span v-else class="muted">—</span>
              </div>

              <div class="prod-mob-box small-box">
                <div class="small muted">หน่วยย่อย</div>
                <template v-if="item.small_unit">
                  <strong>{{ item.small_unit.unit }}</strong>
                  <div class="price-pill small-u" style="margin-top: 4px; display: inline-block">
                    {{ money(item.small_unit.price) }} ฿
                  </div>
                </template>
                <span v-else class="muted">—</span>
              </div>
            </div>
          </article>

          <div v-if="!groupedProducts.length" class="placeholder">ไม่พบรายการสินค้าที่ตรงกับคำค้นหา</div>
        </div>

        <!-- Pagination Footer -->
        <div v-if="meta.total > 0" class="pager">
          <div>
            แสดงลำดับ <b>{{ fmt(meta.from) }} – {{ fmt(meta.to) }}</b> จากทั้งหมด <b>{{ fmt(meta.total) }}</b> รายการ
            <span v-if="meta.total !== summary.total_active_skus" class="muted">
              (จากสินค้าเปิดใช้งานทั้งหมด {{ fmt(summary.total_active_skus) }} รายการ)
            </span>
          </div>
          <div class="pager-btns">
            <button type="button" class="btn light" :disabled="page <= 1" @click="page--">← ก่อนหน้า</button>
            <span class="small" style="font-weight: 700; padding: 0 6px"
              >หน้า {{ meta.current_page }} / {{ meta.last_page }}</span
            >
            <button type="button" class="btn light" :disabled="page >= meta.last_page" @click="page++">ถัดไป →</button>
          </div>
        </div>
      </template>
    </div>

    <div v-if="galleryProduct" class="product-gallery-backdrop" role="presentation" @click.self="closeGallery">
      <section
        class="product-gallery-dialog"
        role="dialog"
        aria-modal="true"
        :aria-label="`รูปสินค้า ${galleryProduct.product_name}`"
        tabindex="0"
        @keydown.esc.prevent="closeGallery"
        @keydown.left.prevent="moveGallery(-1)"
        @keydown.right.prevent="moveGallery(1)"
      >
        <header class="product-gallery-header">
          <div>
            <strong>{{ galleryProduct.product_name }}</strong>
            <small>รหัส {{ galleryProduct.erp_product_code }} · รูปที่ {{ galleryIndex + 1 }} จาก {{ galleryProduct.images.length }}</small>
          </div>
          <button type="button" class="btn light" aria-label="ปิดอัลบั้ม" @click="closeGallery">✕</button>
        </header>

        <div class="product-gallery-stage" @touchstart.passive="startGalleryTouch" @touchend.passive="endGalleryTouch">
          <button v-if="galleryProduct.images.length > 1" type="button" class="gallery-arrow prev" aria-label="รูปก่อนหน้า" @click="moveGallery(-1)">‹</button>
          <img :src="galleryProduct.images[galleryIndex]?.url" :alt="galleryProduct.product_name" />
          <button v-if="galleryProduct.images.length > 1" type="button" class="gallery-arrow next" aria-label="รูปถัดไป" @click="moveGallery(1)">›</button>
          <span class="gallery-counter">{{ galleryIndex + 1 }} / {{ galleryProduct.images.length }}</span>
        </div>

        <div class="product-gallery-thumbnails" aria-label="เลือกภาพ">
          <button
            v-for="(image, index) in galleryProduct.images"
            :key="image.id || image.url"
            type="button"
            :class="{ selected: index === galleryIndex }"
            :aria-label="`ดูรูปที่ ${index + 1}`"
            @click="galleryIndex = index"
          >
            <img :src="image.url" :alt="`รูปที่ ${index + 1}`" />
          </button>
        </div>

        <footer v-if="canManageImages" class="product-gallery-footer">
          <label class="btn primary">
            {{ uploadingCode === galleryProduct.erp_product_code ? 'กำลังอัปโหลด…' : `เพิ่มภาพ (${galleryProduct.images.length}/6)` }}
            <input
              type="file"
              multiple
              accept="image/jpeg,image/png,image/webp"
              :disabled="uploadingCode === galleryProduct.erp_product_code || galleryProduct.images.length >= 6"
              @change="uploadProductImage(galleryProduct.erp_product_code, $event)"
            />
          </label>
          <button
            type="button"
            class="btn light danger"
            :disabled="uploadingCode === galleryProduct.erp_product_code"
            @click="deleteProductImage(galleryProduct.erp_product_code, galleryProduct.images[galleryIndex])"
          >ลบภาพนี้</button>
        </footer>
      </section>
    </div>
  </div>
</template>

<script setup>
import { computed, ref, watch } from 'vue';
import { useQuery, useQueryClient } from '@tanstack/vue-query';
import PageHeader from '../../../shared/components/PageHeader.vue';
import SkeletonBlock from '../../../shared/components/SkeletonBlock.vue';
import { crmGet, crmMutate, fmt, me, money } from '../composables/useCrmSession.js';
import { toast } from '../../../shared/composables/useUiStore.js';

const search = ref('');
const selectedCategory = ref('');
const page = ref(1);
const perPage = ref(50);
const uploadingCode = ref('');
const failedImages = ref(new Set());
const canManageImages = computed(() => me.value?.role === 'admin' || Boolean(me.value?.can_manage_product_images));
const canRequestPrices = computed(() => ['admin', 'manager'].includes(me.value?.role));
const galleryProduct = ref(null);
const galleryIndex = ref(0);
const galleryTouchX = ref(null);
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
    case 'queued': return 'ส่งคำขอแล้ว รอเครื่องต้นทางรับคำสั่ง';
    case 'running': return 'เครื่องต้นทางกำลังอ่านราคาชุด 0 จาก Bplus';
    case 'completed': return `อัปเดตสำเร็จ ${fmt(priceRequest.value.rows)} แถวราคา`;
    case 'failed': return 'อัปเดตไม่สำเร็จ ราคาชุดล่าสุดยังใช้งานได้';
    case 'expired': return 'เครื่องต้นทางยังไม่ตอบกลับ กรุณาลองอีกครั้ง';
    default: return '';
  }
});

watch(() => priceRequest.value?.status, (status, previous) => {
  if (status === 'completed' && previous !== 'completed') {
    queryClient.invalidateQueries({ queryKey: ['crm', 'product-catalog'] });
  }
});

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

const { data, isLoading, isError } = useQuery({
  queryKey: computed(() => ['crm', 'product-catalog', search.value, selectedCategory.value, page.value, perPage.value]),
  queryFn: ({ signal }) => {
    const params = new URLSearchParams();
    if (search.value.trim()) params.set('q', search.value.trim());
    if (selectedCategory.value) params.set('category', selectedCategory.value);
    params.set('page', String(page.value));
    params.set('per_page', String(perPage.value));
    return crmGet(`/product-catalog?${params.toString()}`, { signal });
  },
  placeholderData: (prev) => prev,
});

const groupedProducts = computed(() => data.value?.grouped_products || []);
const categories = computed(() => data.value?.categories || []);
const summary = computed(
  () =>
    data.value?.summary || {
      total_active_skus: 0,
      total_matched_skus: 0,
      total_price_rows: 0,
      multi_unit_skus: 0,
    }
);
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

function fmtQty(v) {
  const n = Number(v);
  if (!Number.isFinite(n)) return '';
  return Number.isInteger(n) ? String(n) : n.toFixed(2).replace(/\.?0+$/, '');
}

function onFilterChanged() {
  page.value = 1;
}

function resetFilters() {
  search.value = '';
  selectedCategory.value = '';
  page.value = 1;
}

function openGallery(item, index = 0) {
  if (!item.images?.length) return;
  galleryProduct.value = item;
  galleryIndex.value = Math.max(0, Math.min(index, item.images.length - 1));
}

function closeGallery() {
  galleryProduct.value = null;
  galleryIndex.value = 0;
  galleryTouchX.value = null;
}

function moveGallery(direction) {
  const count = galleryProduct.value?.images?.length || 0;
  if (count < 2) return;
  galleryIndex.value = (galleryIndex.value + direction + count) % count;
}

function startGalleryTouch(event) {
  galleryTouchX.value = event.changedTouches?.[0]?.clientX ?? null;
}

function endGalleryTouch(event) {
  const startX = galleryTouchX.value;
  const endX = event.changedTouches?.[0]?.clientX;
  galleryTouchX.value = null;
  if (startX === null || endX === undefined) return;
  const delta = endX - startX;
  if (Math.abs(delta) > 45) moveGallery(delta < 0 ? 1 : -1);
}

async function uploadProductImage(erpProductCode, event) {
  const input = event?.target;
  const files = Array.from(input?.files || []);
  if (!files.length) return;

  const match = groupedProducts.value.find((item) => item.erp_product_code === erpProductCode);
  const currentCount = match?.images?.length || 0;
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
      if (match) {
        match.images = result.images;
        match.image_url = result.image_url;
        match.image_count = result.image_count;
      }
      if (galleryProduct.value?.erp_product_code === erpProductCode) {
        galleryProduct.value.images = result.images;
        galleryProduct.value.image_url = result.image_url;
        galleryProduct.value.image_count = result.image_count;
        galleryIndex.value = result.images.length - 1;
      }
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
    const match = groupedProducts.value.find((item) => item.erp_product_code === erpProductCode);
    const result = image.id
      ? await crmMutate(`/products/${encodeURIComponent(erpProductCode)}/images/${image.id}`, 'DELETE')
      : await crmMutate(`/products/${encodeURIComponent(erpProductCode)}/image`, 'DELETE');
    if (match) {
      match.images = result.images;
      match.image_url = result.image_url;
      match.image_count = result.image_count;
    }
    if (galleryProduct.value?.erp_product_code === erpProductCode) {
      galleryProduct.value.images = result.images;
      galleryProduct.value.image_url = result.image_url;
      galleryProduct.value.image_count = result.image_count;
      if (!result.images.length) closeGallery();
      else galleryIndex.value = Math.min(galleryIndex.value, result.images.length - 1);
    }
    toast.success('ลบรูปจากอัลบั้มแล้ว');
  } catch (error) {
    toast.error('ลบรูปไม่สำเร็จ', error?.message || '');
  } finally {
    uploadingCode.value = '';
  }
}
</script>

<style scoped>
.price-sync-actions {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 10px 14px;
  margin-bottom: 14px;
  padding: 12px;
}
.catalog-total-pill {
  background: linear-gradient(135deg, #0284c7 0%, #0ea5e9 100%);
  color: #ffffff;
  border-radius: 999px;
  padding: 10px 18px;
  font-size: 14px;
  font-weight: 600;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex-wrap: wrap;
  gap: 6px;
  max-width: 100%;
  box-shadow: 0 6px 18px rgba(2, 132, 199, 0.24);
}

.catalog-total-pill strong {
  font-size: 16px;
  font-weight: 800;
}

.catalog-filter-bar {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
}

.catalog-search-box {
  flex: 1 1 240px;
  min-width: 0;
  width: 100%;
}

.catalog-search-box input {
  width: 100%;
}

.catalog-table-card {
  overflow: hidden;
}

.catalog-table th {
  position: sticky;
  top: 0;
  z-index: 2;
}

.row-num-badge {
  display: inline-grid;
  place-items: center;
  min-width: 32px;
  height: 28px;
  padding: 0 8px;
  border-radius: 999px;
  background: #f1f5f9;
  color: #475569;
  font-size: 12.5px;
  font-weight: 700;
}

.product-image,
.product-image-placeholder {
  width: 64px;
  height: 64px;
  border-radius: 12px;
}

.product-image {
  display: block;
  margin: 0 auto;
  object-fit: cover;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
}

.product-preview-button {
  position: relative;
  display: block;
  width: 66px;
  margin: 0 auto;
  padding: 0;
  border: 0;
  border-radius: 12px;
  background: transparent;
  cursor: zoom-in;
}

.product-preview-button.mobile {
  width: 56px;
  flex: 0 0 56px;
  margin: 0;
}

.product-image-count {
  position: absolute;
  right: -5px;
  bottom: -5px;
  min-width: 28px;
  padding: 2px 5px;
  border: 2px solid #fff;
  border-radius: 999px;
  background: #0b82c6;
  color: #fff;
  font-size: 10px;
  font-weight: 800;
  line-height: 1.2;
  box-shadow: 0 2px 7px #0f172a33;
}

.product-image-placeholder {
  display: inline-grid;
  place-items: center;
  margin: 0 auto;
  background: #f1f5f9;
  color: #94a3b8;
  border: 1px dashed #cbd5e1;
  font-size: 24px;
}

.product-image-actions,
.mob-image-actions {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 4px;
  margin-top: 6px;
  flex-wrap: wrap;
}

.mob-image-actions {
  width: 66px;
  flex: 0 0 66px;
  margin: 0;
  flex-direction: column;
  gap: 2px;
}

.product-image-actions input,
.mob-image-actions input,
.product-gallery-footer input {
  display: none;
}

.btn.mini {
  min-height: 26px;
  height: 26px;
  padding: 3px 8px;
  font-size: 11px;
  line-height: 1;
  cursor: pointer;
}

.btn.danger {
  color: #dc2626;
  border-color: #fecaca;
  background: #fff7f7;
}

.product-image.mob,
.product-image-placeholder.mob {
  width: 56px;
  height: 56px;
  margin: 0;
  flex: 0 0 56px;
}

.product-gallery-backdrop {
  position: fixed;
  inset: 0;
  z-index: 10000;
  display: grid;
  place-items: center;
  padding: 18px;
  background: rgb(7 16 32 / 82%);
  backdrop-filter: blur(5px);
}

.product-gallery-dialog {
  display: flex;
  flex-direction: column;
  width: min(900px, 100%);
  max-height: min(92vh, 920px);
  overflow: hidden;
  border: 1px solid rgb(255 255 255 / 16%);
  border-radius: 22px;
  background: #fff;
  box-shadow: 0 28px 90px rgb(0 0 0 / 42%);
  outline: none;
}

.product-gallery-header,
.product-gallery-footer {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 14px 18px;
}

.product-gallery-header { border-bottom: 1px solid #e2e8f0; }
.product-gallery-header > div { display: grid; gap: 3px; min-width: 0; }
.product-gallery-header strong { overflow: hidden; color: #0f172a; text-overflow: ellipsis; white-space: nowrap; }
.product-gallery-header small { color: #64748b; }

.product-gallery-stage {
  position: relative;
  display: grid;
  place-items: center;
  min-height: 260px;
  flex: 1;
  overflow: hidden;
  background: #0b1220;
  touch-action: pan-y;
  user-select: none;
}

.product-gallery-stage > img {
  display: block;
  width: 100%;
  height: min(66vh, 680px);
  object-fit: contain;
}

.gallery-arrow {
  position: absolute;
  z-index: 1;
  top: 50%;
  display: grid;
  width: 48px;
  height: 48px;
  place-items: center;
  transform: translateY(-50%);
  border: 1px solid rgb(255 255 255 / 26%);
  border-radius: 50%;
  background: rgb(15 23 42 / 70%);
  color: #fff;
  font-size: 32px;
  line-height: 1;
  cursor: pointer;
}

.gallery-arrow.prev { left: 14px; }
.gallery-arrow.next { right: 14px; }

.gallery-counter {
  position: absolute;
  right: 14px;
  bottom: 14px;
  padding: 5px 10px;
  border-radius: 999px;
  background: rgb(15 23 42 / 76%);
  color: #fff;
  font-size: 12px;
  font-weight: 700;
}

.product-gallery-thumbnails {
  display: flex;
  gap: 8px;
  overflow-x: auto;
  padding: 12px 16px;
}

.product-gallery-thumbnails button {
  flex: 0 0 64px;
  width: 64px;
  height: 64px;
  padding: 2px;
  overflow: hidden;
  border: 2px solid transparent;
  border-radius: 12px;
  background: #f1f5f9;
  cursor: pointer;
}

.product-gallery-thumbnails button.selected { border-color: #0284c7; }
.product-gallery-thumbnails img { width: 100%; height: 100%; object-fit: cover; border-radius: 8px; }
.product-gallery-footer { justify-content: flex-end; border-top: 1px solid #e2e8f0; }
.product-gallery-footer label { cursor: pointer; }

.prod-name-cell {
  display: flex;
  flex-direction: column;
  gap: 5px;
}

.prod-title {
  font-size: 14.5px;
  color: var(--ink);
  line-height: 1.4;
}

.prod-meta-tags {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}

.unit-summary-text {
  font-size: 13.5px;
  font-weight: 600;
  color: #334155;
}

.extra-units-wrap {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
  margin-top: 5px;
}

.extra-unit-chip {
  font-size: 11.5px;
  font-weight: 600;
  color: #475569;
  background: #f1f5f9;
  border-radius: 999px;
  padding: 2px 8px;
}

.unit-cell {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}

.unit-name {
  font-size: 13.5px;
  font-weight: 700;
}

.unit-name.large {
  color: #b45309;
}

.unit-name.small-u {
  color: #0369a1;
}

.unit-qty-chip {
  font-size: 11.5px;
  font-weight: 700;
  color: #92400e;
  background: #fef3c7;
  border-radius: 999px;
  padding: 1px 7px;
}

.goods-code-sub {
  font-size: 11.5px;
  color: #94a3b8;
  margin-top: 2px;
  font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
}

.price-pill {
  display: inline-block;
  border-radius: 999px;
  padding: 5px 12px;
  font-size: 13.5px;
  font-weight: 800;
  white-space: nowrap;
}

.price-pill.large {
  background: #fef3c7;
  color: #92400e;
  border: 1px solid #fde68a;
}

.price-pill.small-u {
  background: #e0f2fe;
  color: #0369a1;
  border: 1px solid #bae6fd;
}

.prod-mob-card {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.prod-mob-head {
  display: flex;
  align-items: flex-start;
  gap: 10px;
}

.prod-mob-prices {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 8px;
}

.prod-mob-box {
  border-radius: 14px;
  padding: 10px 12px;
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.prod-mob-box.large-box {
  background: #fffbeb;
  border: 1px solid #fde68a;
}

.prod-mob-box.small-box {
  background: #f0f9ff;
  border: 1px solid #bae6fd;
}

@media (max-width: 800px) {
  .mob-prod-banner {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    padding: 11px 14px;
    margin-bottom: 12px;
    border-radius: 16px;
    background: #e0f2fe;
    color: #0369a1;
    font-size: 13px;
    font-weight: 600;
  }

  .product-gallery-backdrop { padding: 0; }
  .product-gallery-dialog { width: 100%; max-height: 100dvh; min-height: 100dvh; border-radius: 0; }
  .product-gallery-stage { min-height: 0; }
  .product-gallery-stage > img { height: min(68dvh, 680px); }
  .product-gallery-header, .product-gallery-footer { padding: 12px 14px; }
  .product-gallery-thumbnails { padding: 10px 14px; }
  .gallery-arrow { width: 42px; height: 42px; }
}

@media (max-width: 380px) {
  .prod-mob-prices {
    grid-template-columns: 1fr;
  }
}
</style>
