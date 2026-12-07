<template>
  <FullScreenMobileForm
    :open="open"
    :title="mode === 'swap' ? 'เปลี่ยนสินค้าในรายการ' : 'เลือกสินค้าจากแค็ตตาล็อก'"
    :step-label="headerSubLabel"
    :dirty="mode === 'batch' && batchTotalLines > 0"
    @close="emit('close')"
  >
    <div class="qcp-shell">
      <!-- Search & Category Filters -->
      <div class="qcp-sticky-filters">
        <div class="app-search-pill qcp-search-pill">
          <span class="app-search-ico" aria-hidden="true">🔍</span>
          <input
            ref="searchInputEl"
            v-model="search"
            type="search"
            class="qcp-search-input"
            aria-label="ค้นหาสินค้า รหัส SKU หรือบาร์โค้ด"
            placeholder="ค้นหาชื่อสินค้า รหัส SKU หรือบาร์โค้ด"
            autocomplete="off"
            enterkeyhint="search"
            @keydown.enter.prevent="applyImmediateSearch"
          />
          <button v-if="search" type="button" class="qcp-clear-btn" aria-label="ล้างคำค้นหา" @click="clearSearch">
            <span>✕</span>
          </button>
        </div>

        <div v-if="categories.length" class="qcp-cats" role="tablist" aria-label="หมวดหมู่สินค้า">
          <button
            type="button"
            role="tab"
            :aria-selected="selectedCategory === ''"
            :class="['qcp-cat-chip', { active: selectedCategory === '' }]"
            @click="selectCategory('')"
          >
            ทั้งหมด <span class="qcp-cat-cnt">{{ totalActiveSkus }}</span>
          </button>
          <button
            v-for="cat in categories"
            :key="cat.name"
            type="button"
            role="tab"
            :aria-selected="selectedCategory === cat.name"
            :class="['qcp-cat-chip', { active: selectedCategory === cat.name }]"
            @click="selectCategory(cat.name)"
          >
            {{ cat.name }} <span class="qcp-cat-cnt">{{ cat.count }}</span>
          </button>
        </div>

        <div class="qcp-meta-bar">
          <span v-if="loading && !items.length" class="muted">กำลังโหลดสินค้า…</span>
          <span v-else-if="meta.total > 0" class="muted">
            แสดง {{ items.length }} จาก {{ fmt(meta.total) }} รายการ
            <template v-if="selectedCategory"> · หมวด {{ selectedCategory }}</template>
          </span>
          <span v-else class="muted">ไม่พบสินค้าที่ตรงกับเงื่อนไข</span>
          <span v-if="loading && items.length" class="qcp-updating">กำลังอัปเดต…</span>
        </div>
      </div>

      <!-- Product List -->
      <SkeletonBlock v-if="loading && !items.length" variant="cards" :rows="4" />

      <div v-else-if="loadError && !items.length" class="error">
        {{ loadError }}
        <div class="mt-sm">
          <button type="button" class="btn light qcp-retry-btn" @click="reloadCatalog">ลองโหลดใหม่</button>
        </div>
      </div>

      <div v-else-if="!items.length" class="qcp-empty-card">
        <p class="qcp-empty-title">ไม่พบสินค้าที่ค้นหา</p>
        <p class="small muted">ลองค้นหาด้วยคำสั้นลง รหัส SKU หรือล้างตัวกรองหมวดหมู่</p>
        <button v-if="search || selectedCategory" type="button" class="btn light qcp-retry-btn" @click="resetFilters">
          ล้างคำค้นหาและหมวดหมู่
        </button>
      </div>

      <div v-else class="qcp-list">
        <article v-for="item in items" :key="item.erp_product_code" class="qcp-card">
          <div class="qcp-card-top">
            <!-- 64x64 WebP Cover Photo -->
            <div class="qcp-thumb-wrap">
              <img
                v-if="hasRealCover(item)"
                :src="realCoverUrl(item)"
                :alt="item.product_name"
                class="qcp-thumb"
                width="64"
                height="64"
                loading="lazy"
                decoding="async"
                @error="markImageFailed(realCoverUrl(item))"
              />
              <template v-else-if="hasFallbackCover(item)">
                <img
                  :src="item.fallback_image_url"
                  :alt="item.product_name"
                  class="qcp-thumb is-fallback"
                  width="64"
                  height="64"
                  loading="lazy"
                  decoding="async"
                  @error="markImageFailed(item.fallback_image_url)"
                />
                <span v-if="!item.has_real_image && item.fallback_image_url" class="qcp-fallback-badge">หมวดหมู่</span>
              </template>
              <div v-else class="qcp-thumb qcp-thumb-empty" aria-hidden="true">
                <svg
                  viewBox="0 0 24 24"
                  width="24"
                  height="24"
                  fill="none"
                  stroke="currentColor"
                  stroke-width="1.6"
                  stroke-linecap="round"
                  stroke-linejoin="round"
                >
                  <rect x="3" y="4" width="18" height="16" rx="3" />
                  <circle cx="8.5" cy="9.5" r="1.5" />
                  <path d="m21 15-4.5-4.5a1.5 1.5 0 0 0-2.1 0L7 18" />
                </svg>
              </div>
            </div>

            <!-- Title & SKU Metadata -->
            <div class="qcp-card-info">
              <strong class="qcp-title">{{ item.product_name }}</strong>
              <div class="qcp-tags">
                <span class="qcp-sku">{{ item.erp_product_code }}</span>
                <span v-if="item.category_name" class="qcp-cat-label">{{ item.category_name }}</span>
              </div>
            </div>
          </div>

          <!-- >=44px Unit-Price Action Pills -->
          <div class="qcp-units">
            <div
              v-for="u in unitsOf(item)"
              :key="`${item.erp_product_code}-${u.unit}-${u.price}`"
              class="qcp-unit-group"
            >
              <button
                v-if="mode === 'batch' && stagedQty(item, u) > 0"
                type="button"
                class="qcp-unit-minus"
                :aria-label="`ลด ${item.product_name} (${u.unit}) 1 ชิ้น`"
                @click="decrementBatch(item, u)"
              >
                −
              </button>
              <button
                type="button"
                :class="['qcp-unit-btn', { picked: mode === 'batch' && totalQtyInQuote(item, u) > 0 }]"
                @click="handleUnitTap(item, u)"
              >
                <span class="qcp-unit-label">
                  {{ u.unit }}
                  <span v-if="Number(u.unit_qty) > 1" class="qcp-unit-qty">×{{ fmtQty(u.unit_qty) }}</span>
                </span>
                <strong class="qcp-unit-price">฿{{ money(u.price) }}</strong>
                <span v-if="mode === 'batch' && totalQtyInQuote(item, u) > 0" class="qcp-in-quote">
                  ✓ ในใบ ({{ fmtQty(totalQtyInQuote(item, u)) }})
                </span>
              </button>
            </div>
          </div>
        </article>

        <!-- Load More Pagination -->
        <div v-if="hasMore" class="qcp-load-more-wrap">
          <button type="button" class="btn light qcp-load-more-btn" :disabled="loadingMore" @click="loadMore">
            {{ loadingMore ? 'กำลังโหลดเพิ่มเติม…' : `ดูเพิ่มเติม (${fmt(remainingCount)} รายการ)` }}
          </button>
        </div>
      </div>
    </div>

    <template #footer="{ requestClose }">
      <template v-if="mode === 'batch'">
        <div class="qcp-foot-bar">
          <div class="qcp-foot-summary">
            <template v-if="batchTotalLines > 0">
              <strong>เลือกแล้ว {{ batchTotalLines }} รายการ · ฿{{ money(batchTotalAmount) }}</strong>
              <small>แตะหน่วยสินค้าเพิ่มได้ต่อเนื่อง แล้วกดเสร็จสิ้น</small>
            </template>
            <template v-else>
              <strong>แตะหน่วยสินค้าเพื่อเพิ่มลงใบเสนอราคา</strong>
              <small v-if="existingCount > 0">มีในใบแล้ว {{ existingCount }} รายการ</small>
            </template>
          </div>
          <div class="qcp-foot-actions">
            <button v-if="batchTotalLines > 0" type="button" class="btn qcp-foot-btn" @click="requestClose">
              ยกเลิก
            </button>
            <button type="button" class="btn primary qcp-foot-btn qcp-foot-done" @click="commitBatch">
              {{ batchTotalLines > 0 ? `✓ เสร็จสิ้น (${batchTotalLines})` : 'เสร็จสิ้น' }}
            </button>
          </div>
        </div>
      </template>
      <template v-else>
        <div class="qcp-foot-bar qcp-foot-swap">
          <span class="small muted">แตะราคาหน่วยที่ต้องการเพื่อแทนที่รายการเดิม</span>
          <button type="button" class="btn qcp-foot-btn" @click="emit('close')">ยกเลิก</button>
        </div>
      </template>
    </template>
  </FullScreenMobileForm>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import FullScreenMobileForm from '../../../shared/components/FullScreenMobileForm.vue';
import SkeletonBlock from '../../../shared/components/SkeletonBlock.vue';
import { crmGet, fmt, money } from '../composables/useCrmSession.js';

const props = defineProps({
  open: { type: Boolean, default: false },
  mode: { type: String, default: 'batch' },
  existingItems: { type: Array, default: () => [] },
  swapLabel: { type: String, default: '' },
});

const emit = defineEmits(['close', 'apply-batch', 'select-single']);

const PER_PAGE = 30;

const searchInputEl = ref(null);
const search = ref('');
const appliedSearch = ref('');
const selectedCategory = ref('');
const page = ref(1);
const items = ref([]);
const categories = ref([]);
const totalActiveSkus = ref(0);
const meta = ref({ current_page: 1, last_page: 1, per_page: PER_PAGE, total: 0 });
const loading = ref(false);
const loadingMore = ref(false);
const loadError = ref('');
const failedImages = ref(new Set());

/** Staged multi-add items for current picker session keyed by `sku::unit` */
const stagedMap = ref({});

let debounceTimer = null;
let activeController = null;
let fetchSeq = 0;

const existingCount = computed(() => (props.existingItems || []).filter((it) => it?.product_name).length);

const existingQtyLookup = computed(() => {
  const map = new Map();
  for (const row of props.existingItems || []) {
    if (!row?.erp_product_code || !row?.unit) continue;
    const key = selectionKey(row.erp_product_code, row.unit);
    map.set(key, (map.get(key) || 0) + (Number(row.qty) || 0));
  }
  return map;
});

const stagedEntries = computed(() => Object.values(stagedMap.value));
const batchTotalLines = computed(() => stagedEntries.value.length);
const batchTotalAmount = computed(() =>
  stagedEntries.value.reduce((sum, entry) => sum + Number(entry.qty || 0) * Number(entry.unit?.price || 0), 0)
);

const headerSubLabel = computed(() => {
  if (props.mode === 'swap') {
    return props.swapLabel ? `แทนที่: ${props.swapLabel}` : 'แตะเลือกสินค้าและหน่วยใหม่';
  }
  if (batchTotalLines.value > 0) {
    return `เลือกเพิ่มแล้ว ${batchTotalLines.value} รายการ`;
  }
  return existingCount.value > 0 ? `ในใบเสนอราคา ${existingCount.value} รายการ` : 'โหมดเพิ่มหลายรายการ';
});

const hasMore = computed(() => Number(meta.value.current_page || 1) < Number(meta.value.last_page || 1));
const remainingCount = computed(() => Math.max(0, Number(meta.value.total || 0) - items.value.length));

function selectionKey(code, unit) {
  return `${String(code || '').trim()}::${String(unit || '').trim()}`;
}

function fmtQty(v) {
  const n = Number(v);
  if (!Number.isFinite(n)) return '';
  return Number.isInteger(n) ? String(n) : n.toFixed(2).replace(/\.?0+$/, '');
}

function unitsOf(item) {
  const units = [item?.small_unit, ...(item?.extra_units || []), item?.large_unit].filter((u) => u && u.unit);
  if (units.length) return units;
  if (item?.unit) {
    return [{ unit: item.unit, price: Number(item.price || item.default_price || 0), unit_qty: 1, goods_codes: [] }];
  }
  return [];
}

function realCoverUrl(item) {
  return item?.image_url || item?.images?.[0]?.url || '';
}

function hasRealCover(item) {
  const url = realCoverUrl(item);
  return Boolean(url) && !failedImages.value.has(url);
}

function hasFallbackCover(item) {
  const url = item?.fallback_image_url || '';
  return Boolean(url) && !failedImages.value.has(url);
}

function markImageFailed(url) {
  if (!url) return;
  const next = new Set(failedImages.value);
  next.add(url);
  failedImages.value = next;
}

function stagedQty(item, u) {
  return Number(stagedMap.value[selectionKey(item.erp_product_code, u.unit)]?.qty || 0);
}

function totalQtyInQuote(item, u) {
  const key = selectionKey(item.erp_product_code, u.unit);
  return (existingQtyLookup.value.get(key) || 0) + stagedQty(item, u);
}

function buildProductPayload(item) {
  return {
    erp_product_code: item.erp_product_code,
    product_name: item.product_name,
    category_name: item.category_name || '',
    image_url: item.image_url || item.images?.[0]?.url || null,
    fallback_image_url: item.fallback_image_url || null,
    fallback_label: item.fallback_label || null,
    has_real_image: Boolean(item.has_real_image),
    unit_options: unitsOf(item).map((unitOpt) => ({
      unit: unitOpt.unit,
      price: Number(unitOpt.price || 0),
      unit_qty: Number(unitOpt.unit_qty || 1),
    })),
  };
}

function handleUnitTap(item, u) {
  const productPayload = buildProductPayload(item);
  const unitPayload = {
    unit: u.unit,
    price: Number(u.price || 0),
    unit_qty: Number(u.unit_qty || 1),
  };

  if (props.mode === 'swap') {
    emit('select-single', { product: productPayload, unit: unitPayload });
    return;
  }

  const key = selectionKey(item.erp_product_code, u.unit);
  const existing = stagedMap.value[key];
  stagedMap.value = {
    ...stagedMap.value,
    [key]: {
      key,
      product: productPayload,
      unit: unitPayload,
      qty: existing ? existing.qty + 1 : 1,
    },
  };
}

function decrementBatch(item, u) {
  const key = selectionKey(item.erp_product_code, u.unit);
  const existing = stagedMap.value[key];
  if (!existing) return;
  const nextMap = { ...stagedMap.value };
  if (existing.qty <= 1) {
    delete nextMap[key];
  } else {
    nextMap[key] = { ...existing, qty: existing.qty - 1 };
  }
  stagedMap.value = nextMap;
}

function commitBatch() {
  if (stagedEntries.value.length > 0) {
    emit('apply-batch', stagedEntries.value);
  }
  emit('close');
}

async function fetchCatalog({ reset = false } = {}) {
  if (!props.open) return;
  if (activeController) activeController.abort();
  activeController = new AbortController();
  const seq = ++fetchSeq;

  const targetPage = reset ? 1 : page.value;
  if (reset) {
    loading.value = true;
    loadError.value = '';
  } else {
    loadingMore.value = true;
  }

  try {
    const params = new URLSearchParams();
    params.set('per_page', String(PER_PAGE));
    params.set('page', String(targetPage));
    if (selectedCategory.value) params.set('category', selectedCategory.value);
    if (appliedSearch.value) params.set('q', appliedSearch.value);

    const res = await crmGet(`/product-catalog?${params.toString()}`, { signal: activeController.signal });
    if (seq !== fetchSeq) return;

    let rows = res?.grouped_products || [];
    if (!rows.length && res?.products?.length && !res?.grouped_products) {
      rows = res.products.map((p) => ({
        erp_product_code: p.erp_product_code,
        product_name: p.product_name,
        category_name: '',
        image_url: null,
        fallback_image_url: null,
        has_real_image: false,
        small_unit: { unit: p.unit || 'ชิ้น', price: Number(p.price || 0), unit_qty: 1 },
        extra_units: [],
        large_unit: null,
      }));
    }

    if (reset) {
      items.value = rows;
    } else {
      const seen = new Set(items.value.map((it) => it.erp_product_code));
      const merged = [...items.value];
      for (const r of rows) {
        if (!seen.has(r.erp_product_code)) {
          seen.add(r.erp_product_code);
          merged.push(r);
        }
      }
      items.value = merged;
    }

    if (Array.isArray(res?.categories) && res.categories.length) {
      categories.value = res.categories;
    }
    if (res?.summary?.total_active_skus != null) {
      totalActiveSkus.value = Number(res.summary.total_active_skus);
    }
    meta.value = res?.meta || {
      current_page: targetPage,
      last_page: targetPage,
      per_page: PER_PAGE,
      total: items.value.length,
    };
    page.value = Number(meta.value.current_page || targetPage);
  } catch (err) {
    if (err?.name === 'AbortError' || seq !== fetchSeq) return;
    loadError.value = err?.message || 'โหลดรายการสินค้าไม่สำเร็จ';
  } finally {
    if (seq === fetchSeq) {
      loading.value = false;
      loadingMore.value = false;
    }
  }
}

function reloadCatalog() {
  page.value = 1;
  fetchCatalog({ reset: true });
}

function loadMore() {
  if (loadingMore.value || !hasMore.value) return;
  page.value += 1;
  fetchCatalog({ reset: false });
}

function selectCategory(catName) {
  if (selectedCategory.value === catName) return;
  selectedCategory.value = catName;
  page.value = 1;
  fetchCatalog({ reset: true });
}

function applyImmediateSearch() {
  clearTimeout(debounceTimer);
  appliedSearch.value = search.value.trim();
  page.value = 1;
  fetchCatalog({ reset: true });
}

function clearSearch() {
  search.value = '';
  applyImmediateSearch();
  nextTick(() => searchInputEl.value?.focus());
}

function resetFilters() {
  search.value = '';
  appliedSearch.value = '';
  selectedCategory.value = '';
  page.value = 1;
  fetchCatalog({ reset: true });
}

watch(search, (val) => {
  if (!props.open) return;
  clearTimeout(debounceTimer);
  const trimmed = val.trim();
  if (trimmed === appliedSearch.value) return;
  debounceTimer = setTimeout(() => {
    appliedSearch.value = trimmed;
    page.value = 1;
    fetchCatalog({ reset: true });
  }, 240);
});

watch(
  () => props.open,
  async (isOpen) => {
    if (isOpen) {
      stagedMap.value = {};
      loadError.value = '';
      page.value = 1;
      await fetchCatalog({ reset: true });
      await nextTick();
      if (window.innerWidth > 800) {
        searchInputEl.value?.focus();
      }
    } else {
      clearTimeout(debounceTimer);
      if (activeController) activeController.abort();
    }
  }
);

onBeforeUnmount(() => {
  clearTimeout(debounceTimer);
  if (activeController) activeController.abort();
});
</script>

<style scoped>
.qcp-shell {
  display: grid;
  gap: 12px;
}

.qcp-sticky-filters {
  position: sticky;
  top: -18px;
  z-index: 3;
  background: var(--bg);
  margin: -18px -18px 0;
  padding: 12px 18px 10px;
  border-bottom: 1px solid #e2e8f0;
  display: grid;
  gap: 10px;
}

.qcp-search-pill .qcp-search-input {
  min-height: 46px;
  font-size: 16px;
  padding: 10px 48px 10px 38px;
}

.qcp-search-input::-webkit-search-cancel-button {
  -webkit-appearance: none;
  appearance: none;
}

.qcp-clear-btn {
  position: absolute;
  right: 2px;
  top: 50%;
  transform: translateY(-50%);
  width: 44px;
  height: 44px;
  border: 0;
  background: transparent;
  display: grid;
  place-items: center;
  padding: 0;
  cursor: pointer;
}

.qcp-clear-btn span {
  width: 28px;
  height: 28px;
  border-radius: 999px;
  background: #e2e8f0;
  color: #334155;
  font-size: 12px;
  font-weight: 700;
  display: grid;
  place-items: center;
}

.qcp-cats {
  display: flex;
  gap: 8px;
  overflow-x: auto;
  padding-bottom: 2px;
  -webkit-overflow-scrolling: touch;
  scrollbar-width: none;
}

.qcp-cats::-webkit-scrollbar {
  display: none;
}

.qcp-cat-chip {
  flex: 0 0 auto;
  display: inline-flex;
  align-items: center;
  gap: 6px;
  min-height: 44px;
  padding: 8px 14px;
  border-radius: 999px;
  border: 1px solid #d5e0ec;
  background: #ffffff;
  color: #334155;
  font-size: 13.5px;
  font-weight: 600;
  white-space: nowrap;
}

.qcp-cat-chip.active {
  background: #0284c7;
  border-color: #0284c7;
  color: #ffffff;
}

.qcp-cat-cnt {
  font-size: 11.5px;
  font-weight: 700;
  padding: 1px 7px;
  border-radius: 999px;
  background: rgba(15, 23, 42, 0.08);
}

.qcp-cat-chip.active .qcp-cat-cnt {
  background: rgba(255, 255, 255, 0.22);
  color: #ffffff;
}

.qcp-meta-bar {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 8px;
  font-size: 12.5px;
}

.qcp-updating {
  color: #0284c7;
  font-weight: 600;
}

.qcp-list {
  display: grid;
  gap: 10px;
}

.qcp-card {
  background: #ffffff;
  border: 1px solid #dbe4ef;
  border-radius: 16px;
  padding: 12px;
  display: grid;
  gap: 10px;
  box-shadow: 0 2px 8px rgba(15, 23, 42, 0.03);
}

.qcp-card-top {
  display: flex;
  align-items: flex-start;
  gap: 12px;
  min-width: 0;
}

.qcp-thumb-wrap {
  position: relative;
  width: 64px;
  height: 64px;
  flex: 0 0 64px;
}

.qcp-thumb {
  display: block;
  width: 64px;
  height: 64px;
  border-radius: 10px;
  object-fit: cover;
  background: #ffffff;
  border: 1px solid #cbd5e1;
}

.qcp-thumb.is-fallback {
  border-color: #e2e8f0;
}

.qcp-thumb-empty {
  display: grid;
  place-items: center;
  background: #f8fafc;
  color: #94a3b8;
  border: 1px dashed #cbd5e1;
}

.qcp-fallback-badge {
  position: absolute;
  right: 3px;
  bottom: 3px;
  padding: 1px 5px;
  border-radius: 4px;
  background: rgba(15, 23, 42, 0.78);
  color: #f8fafc;
  font-size: 9.5px;
  font-weight: 700;
  line-height: 1.25;
  pointer-events: none;
}

.qcp-card-info {
  flex: 1;
  min-width: 0;
  display: grid;
  gap: 5px;
}

.qcp-title {
  font-size: 15px;
  line-height: 1.38;
  color: #0f172a;
  overflow-wrap: anywhere;
}

.qcp-tags {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}

.qcp-sku {
  display: inline-flex;
  align-items: center;
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  font-size: 12px;
  font-weight: 700;
  color: #0369a1;
  background: #eff6ff;
  border: 1px solid #dbeafe;
  border-radius: 6px;
  padding: 2px 7px;
  white-space: nowrap;
}

.qcp-cat-label {
  font-size: 11.5px;
  font-weight: 600;
  color: #475569;
  background: #f1f5f9;
  border-radius: 6px;
  padding: 2px 8px;
}

.qcp-units {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.qcp-unit-group {
  display: inline-flex;
  align-items: stretch;
  gap: 4px;
  max-width: 100%;
}

.qcp-unit-minus {
  width: 44px;
  min-width: 44px;
  min-height: 44px;
  border-radius: 12px;
  border: 1px solid #fda4af;
  background: #fff1f2;
  color: #be123c;
  font-size: 20px;
  font-weight: 700;
  display: grid;
  place-items: center;
  padding: 0;
}

.qcp-unit-btn {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
  min-height: 44px;
  padding: 8px 13px;
  border-radius: 12px;
  border: 1px solid #93c5fd;
  background: #f0f9ff;
  color: #0369a1;
  font-size: 13.5px;
  font-weight: 600;
  text-align: left;
  transition:
    transform 0.12s ease,
    background-color 0.12s ease;
}

.qcp-unit-btn:active {
  transform: scale(0.97);
}

.qcp-unit-btn.picked {
  border-color: #16a34a;
  background: #ecfdf5;
  color: #15803d;
}

.qcp-unit-label {
  display: inline-flex;
  align-items: center;
  gap: 4px;
}

.qcp-unit-qty {
  font-size: 11px;
  font-weight: 800;
  padding: 1px 5px;
  border-radius: 4px;
  background: rgba(15, 23, 42, 0.08);
  color: #334155;
}

.qcp-unit-price {
  font-variant-numeric: tabular-nums;
  font-size: 14.5px;
  font-weight: 800;
  color: #0f172a;
}

.qcp-in-quote {
  font-size: 12px;
  font-weight: 800;
  color: #ffffff;
  background: #16a34a;
  border-radius: 999px;
  padding: 2px 8px;
  white-space: nowrap;
}

.qcp-empty-card {
  background: #ffffff;
  border: 1px dashed #cbd5e1;
  border-radius: 16px;
  padding: 28px 16px;
  text-align: center;
}

.qcp-empty-title {
  margin: 0 0 6px;
  font-size: 15.5px;
  font-weight: 700;
}

.qcp-retry-btn,
.qcp-load-more-btn {
  min-height: 44px;
}

.qcp-load-more-wrap {
  display: grid;
  padding: 4px 0 8px;
}

.qcp-foot-bar {
  width: 100%;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
}

.qcp-foot-swap {
  flex-wrap: wrap;
}

.qcp-foot-summary {
  min-width: 0;
  display: grid;
  gap: 2px;
}

.qcp-foot-summary strong {
  font-size: 14.5px;
  color: #0f172a;
  font-variant-numeric: tabular-nums;
}

.qcp-foot-summary small {
  font-size: 12px;
  color: var(--muted);
}

.qcp-foot-actions {
  display: flex;
  gap: 8px;
  align-items: center;
  flex-shrink: 0;
}

.qcp-foot-btn {
  min-height: 46px;
  padding: 10px 18px;
  font-size: 15px;
  border-radius: 12px;
}

.qcp-foot-done {
  background: linear-gradient(135deg, #1aa36f, #168a65);
  border-color: #168a65;
  color: #ffffff;
}

@media (max-width: 640px) {
  .qcp-sticky-filters {
    top: -18px;
    padding: 10px 14px;
  }

  .qcp-foot-bar {
    flex-direction: column;
    align-items: stretch;
  }

  .qcp-foot-actions {
    width: 100%;
  }

  .qcp-foot-actions > .btn {
    flex: 1;
  }
}
</style>
