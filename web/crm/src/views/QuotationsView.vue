<template>
  <div class="qt-page">
    <!-- ================= List View ================= -->
    <template v-if="!route.query.id">
      <DocumentHeading title="ใบเสนอราคา" english-title="Quotations">
        <template v-if="!isExecutive" #actions>
          <button type="button" class="btn qt-green qt-create-btn" @click="openCreate()">＋ สร้างใบเสนอราคา</button>
        </template>
      </DocumentHeading>

      <!-- Status Segmented Tabs & Search Bar -->
      <div class="qt-toolbar">
        <div class="segmented-tabs qt-seg" role="tablist" aria-label="กรองตามสถานะใบเสนอราคา">
          <button
            v-for="tab in statusTabs"
            :key="tab.value"
            type="button"
            role="tab"
            :aria-selected="statusFilter === tab.value"
            :class="['btn', { primary: statusFilter === tab.value }]"
            @click="statusFilter = tab.value"
          >
            {{ tab.label }} <span class="qt-tab-cnt">{{ tab.count }}</span>
          </button>
        </div>

        <div class="app-search-pill qt-search-pill">
          <span class="app-search-ico" aria-hidden="true">🔍</span>
          <input
            id="qt-q"
            v-model="listFilter"
            type="search"
            class="qt-search-input"
            aria-label="ค้นหาใบเสนอราคา"
            placeholder="ค้นหาเลขที่ QT, ชื่อลูกค้า หรือเบอร์โทร"
            autocomplete="off"
          />
          <button
            v-if="listFilter"
            type="button"
            class="qt-search-clear"
            aria-label="ล้างคำค้นหา"
            @click="clearListSearch"
          >
            <span>✕</span>
          </button>
        </div>
      </div>

      <!-- Loading / Empty -->
      <div v-if="listLoading && !allQuotes.length" class="card panel-pad">
        <SkeletonBlock variant="table" :rows="5" />
      </div>

      <div v-else-if="!filteredQuotes.length" class="card qt-empty-card">
        <div class="placeholder">
          {{ allQuotes.length || appliedListSearch ? 'ไม่พบใบเสนอราคาที่ค้นหา' : 'ยังไม่มีใบเสนอราคา' }}
        </div>
        <button
          v-if="listFilter || statusFilter"
          type="button"
          class="btn light qt-reset-btn"
          @click="resetListFilters"
        >
          แสดงทั้งหมด
        </button>
      </div>

      <template v-else>
        <!-- Mobile Native Cards (<= 800px) -->
        <div class="mob-only qt-mob-list">
          <article
            v-for="q in filteredQuotes"
            :key="`mob-${q.id}`"
            class="card qt-mob-card"
            tabindex="0"
            @click="openQuote(q.id)"
            @keydown.enter.prevent="openQuote(q.id)"
          >
            <div class="qt-mob-row1">
              <strong class="qt-mob-cust">{{ q.customer_name }}</strong>
              <span class="qt-mob-total">฿{{ money(q.total) }}</span>
            </div>

            <div class="qt-mob-row2">
              <span class="qt-code">{{ q.quote_no }}</span>
              <span class="qt-mob-date">{{ thaiDate(q.created_at) }} {{ hhmm(q.created_at) }}</span>
              <span :class="['qt-badge', q.status]">{{ statusLabel(q.status) }}</span>
            </div>

            <div class="qt-mob-row3">
              <span class="qt-mob-meta">
                {{ q.items_count ?? 0 }} รายการ ·
                {{ q.view_count ? `เปิดดู ${q.view_count} ครั้ง` : 'ยังไม่เปิดดู' }}
              </span>
              <div v-if="q.status === 'active'" class="qt-mob-quick-icons" @click.stop>
                <button
                  type="button"
                  class="qt-mini-action line"
                  :aria-label="`ส่งใบเสนอราคา ${q.quote_no} ทาง LINE`"
                  @click="shareLine(q)"
                >
                  LINE
                </button>
                <button
                  type="button"
                  class="qt-mini-action"
                  :aria-label="`คัดลอกลิงก์ ${q.quote_no}`"
                  @click="copyLink(q)"
                >
                  ลิงก์
                </button>
              </div>
            </div>
          </article>
        </div>

        <!-- Desktop Crisp Table (> 800px) -->
        <section class="card desktop-only qt-table-card">
          <div class="table-wrap">
            <table class="table qt-table">
              <thead>
                <tr>
                  <th>เลขที่</th>
                  <th>วันที่</th>
                  <th>ลูกค้า</th>
                  <th>ยืนราคาถึง</th>
                  <th class="r">รายการ</th>
                  <th class="r">ยอดรวม</th>
                  <th>ผู้เสนอราคา</th>
                  <th>สถานะ</th>
                  <th class="r">เปิดดู</th>
                  <th></th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="q in filteredQuotes" :key="q.id" @click="openQuote(q.id)">
                  <td class="qt-no">{{ q.quote_no }}</td>
                  <td class="nowrap">
                    {{ thaiDate(q.created_at) }} <span class="qt-dim">{{ hhmm(q.created_at) }}</span>
                  </td>
                  <td class="qt-cust-cell">
                    <strong>{{ q.customer_name }}</strong>
                    <small v-if="q.customer_phone" class="qt-dim qt-sub-phone">{{ q.customer_phone }}</small>
                  </td>
                  <td :class="['nowrap', { 'qt-late': q.status === 'expired' }]">
                    {{ thaiDate(q.valid_until) }}
                  </td>
                  <td class="r">{{ q.items_count ?? '-' }}</td>
                  <td class="r qt-amt">฿{{ money(q.total) }}</td>
                  <td class="qt-dim">{{ q.staff_name || '-' }}</td>
                  <td>
                    <span :class="['qt-badge', q.status]">{{ statusLabel(q.status) }}</span>
                  </td>
                  <td class="r qt-dim">{{ q.view_count ? `${q.view_count} ครั้ง` : '—' }}</td>
                  <td class="r" @click.stop>
                    <button type="button" class="btn light qt-sm" @click="openQuote(q.id)">ดู / พิมพ์</button>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </section>
      </template>
    </template>

    <!-- ================= Detail / Preview View ================= -->
    <template v-else>
      <div class="qt-detail">
        <!-- Desktop Top Action Bar -->
        <div class="desktop-only qt-desktop-actions">
          <button type="button" class="btn" @click="goBackToList">← กลับรายการ</button>
          <template v-if="current">
            <button type="button" class="btn primary" @click="printDoc">🖨 พิมพ์ใบเสนอราคา (A4)</button>
            <template v-if="current.status === 'active'">
              <button type="button" class="btn qt-line" @click="shareLine(current)">ส่งทาง LINE</button>
              <button
                v-if="current.can_send_line && !isExecutive"
                type="button"
                class="btn"
                :disabled="sending"
                @click="sendLine"
              >
                {{ sending ? 'กำลังส่ง…' : '💬 ส่งเข้าแชทร้าน' }}
              </button>
              <button type="button" class="btn" @click="copyLink(current)">คัดลอกลิงก์</button>
              <a class="btn" :href="`${current.share_url}?size=80`" target="_blank" rel="noopener">ใบเล็ก 80mm</a>
            </template>
            <button v-if="!isExecutive" type="button" class="btn" @click="openCreate(current)">ทำซ้ำใบนี้</button>
            <button
              v-if="current.status === 'active' && !isExecutive"
              type="button"
              class="btn danger qt-push"
              @click="revoke"
            >
              ยกเลิกใบนี้
            </button>
            <span v-else-if="current.status !== 'active'" :class="['qt-badge', current.status, 'qt-push']">
              {{ statusLabel(current.status) }}
            </span>
          </template>
        </div>

        <SkeletonBlock v-if="!current" variant="card" />

        <template v-else>
          <!-- Hero Summary Card -->
          <section class="card qt-hero">
            <div class="qt-hero-top">
              <div class="qt-hero-badges">
                <button type="button" class="btn light mob-only qt-mob-back-pill" @click="goBackToList">
                  ← รายการ
                </button>
                <span class="qt-code qt-code-lg">{{ current.quote_no }}</span>
                <span :class="['qt-badge', current.status]">{{ statusLabel(current.status) }}</span>
              </div>
              <div class="qt-hero-total-wrap">
                <small class="muted">ยอดสุทธิ</small>
                <strong class="qt-hero-total">฿{{ money(current.total) }}</strong>
              </div>
            </div>

            <div class="qt-hero-customer">
              <h2>{{ current.customer_name }}</h2>
              <div class="qt-hero-sub">
                <span v-if="current.erp_customer_code" class="qt-code">{{ current.erp_customer_code }}</span>
                <span v-if="current.customer_address" class="muted">{{ current.customer_address }}</span>
              </div>
            </div>

            <div class="qt-hero-contacts">
              <a
                v-if="current.customer_phone"
                :href="`tel:${cleanPhone(current.customer_phone)}`"
                class="btn light qt-tel-btn"
              >
                📞 โทร {{ current.customer_phone }}
              </a>
              <button
                v-if="current.status === 'active' && current.can_send_line && !isExecutive"
                type="button"
                class="btn qt-line-oa-btn"
                :disabled="sending"
                @click="sendLine"
              >
                {{ sending ? 'กำลังส่ง…' : '💬 ส่งเข้าแชทร้าน (LINE OA)' }}
              </button>
            </div>

            <p class="qt-seen">
              {{ current.view_count ? `ลูกค้าเปิดดูแล้ว ${current.view_count} ครั้ง` : 'ลูกค้ายังไม่เปิดดูลิงก์' }}
              · ยืนราคาถึง {{ thaiDateLong(current.valid_until) }}
              <template v-if="current.staff_name"> · โดย {{ current.staff_name }}</template>
            </p>

            <!-- Compact VAT Breakdown -->
            <div class="qt-hero-vat">
              <div>
                <span>รวมสินค้า</span>
                <b>฿{{ money(current.subtotal) }}</b>
              </div>
              <div v-if="Number(current.discount) > 0">
                <span>ส่วนลด</span>
                <b class="qt-late">−฿{{ money(current.discount) }}</b>
              </div>
              <div>
                <span>ก่อน VAT</span>
                <b>฿{{ money(current.before_vat) }}</b>
              </div>
              <div>
                <span>VAT {{ current.vat_rate ?? 7 }}%</span>
                <b>฿{{ money(current.vat) }}</b>
              </div>
            </div>
          </section>

          <!-- Segmented Preview Mode Switcher -->
          <div class="segmented-tabs qt-seg" role="tablist" aria-label="รูปแบบการแสดงผลใบเสนอราคา">
            <button
              type="button"
              role="tab"
              :aria-selected="previewMode === 'items'"
              :class="['btn', { primary: previewMode === 'items' }]"
              @click="previewMode = 'items'"
            >
              รายการสินค้า (มือถือ)
            </button>
            <button
              type="button"
              role="tab"
              :aria-selected="previewMode === 'a4'"
              :class="['btn', { primary: previewMode === 'a4' }]"
              @click="previewMode = 'a4'"
            >
              เอกสาร A4
            </button>
            <button
              type="button"
              role="tab"
              :aria-selected="previewMode === 'receipt80'"
              :class="['btn', { primary: previewMode === 'receipt80' }]"
              @click="previewMode = 'receipt80'"
            >
              ใบเล็ก 80mm
            </button>
          </div>

          <!-- Mode 1: Mobile-Friendly Native Item Cards -->
          <div v-if="previewMode === 'items'" class="qt-detail-items-wrap">
            <article v-for="item in current.items || []" :key="item.id || item.line_no" class="card qt-detail-item">
              <div class="qt-detail-item-top">
                <span class="qt-line-no">#{{ item.line_no }}</span>
                <div class="qt-detail-item-title">
                  <strong>{{ item.product_name }}</strong>
                  <span v-if="item.erp_product_code" class="qt-code">{{ item.erp_product_code }}</span>
                </div>
                <strong class="qt-detail-item-amt">฿{{ money(item.amount) }}</strong>
              </div>
              <div class="qt-detail-item-meta">
                <span>{{ fmtQty(item.qty) }} {{ item.unit || 'ชิ้น' }} × ฿{{ money(item.unit_price) }}</span>
                <span v-if="Number(item.line_discount) > 0" class="qt-late">
                  ส่วนลด −฿{{ money(item.line_discount) }}
                </span>
              </div>
            </article>

            <div class="card qt-detail-summary">
              <div v-if="current.total_text" class="qt-baht-text">({{ current.total_text }})</div>
              <div v-if="current.note" class="qt-note-box">
                <small class="muted">หมายเหตุ / เงื่อนไข</small>
                <p>{{ current.note }}</p>
              </div>
              <div class="qt-summary-rows">
                <div>
                  <span>รวมเงิน</span>
                  <b>฿{{ money(current.subtotal) }}</b>
                </div>
                <div v-if="Number(current.discount) > 0" class="qt-late">
                  <span>ส่วนลดท้ายบิล</span>
                  <b>−฿{{ money(current.discount) }}</b>
                </div>
                <div>
                  <span>มูลค่าก่อนภาษี</span>
                  <span>฿{{ money(current.before_vat) }}</span>
                </div>
                <div>
                  <span>ภาษีมูลค่าเพิ่ม {{ current.vat_rate ?? 7 }}%</span>
                  <span>฿{{ money(current.vat) }}</span>
                </div>
                <div class="grand">
                  <span>จำนวนเงินรวมทั้งสิ้น</span>
                  <strong>฿{{ money(current.total) }}</strong>
                </div>
              </div>
            </div>
          </div>

          <!-- Mode 2: A4 Embedded Document -->
          <div v-else-if="previewMode === 'a4'" class="qt-frame-shell">
            <iframe
              ref="docFrame"
              :key="`a4-${current.id}`"
              class="qt-paper"
              :src="embedUrlOf(current)"
              :style="{ height: frameHeight }"
              :title="`ใบเสนอราคา ${current.quote_no}`"
              @load="onDocFrameLoad"
            ></iframe>
          </div>

          <!-- Mode 3: 80mm Thermal Receipt Preview -->
          <div v-else class="qt-frame-shell qt-receipt-shell">
            <iframe
              ref="receiptFrame"
              :key="`80-${current.id}`"
              class="qt-paper qt-paper-80"
              :src="embedUrlOf(current, '80')"
              :style="{ height: receiptHeight }"
              :title="`ใบเสนอราคา 80mm ${current.quote_no}`"
              @load="onReceiptFrameLoad"
            ></iframe>
          </div>

          <!-- Sticky Mobile Bottom Action Bar -->
          <div class="mob-only qt-sticky-bar" role="region" aria-label="คำสั่งด่วนใบเสนอราคา">
            <template v-if="current.status === 'active'">
              <button
                v-if="current.can_send_line && !isExecutive"
                type="button"
                class="btn qt-line-oa-btn qt-sticky-btn"
                :disabled="sending"
                @click="sendLine"
              >
                {{ sending ? 'กำลังส่ง…' : '💬 แชทร้าน' }}
              </button>
              <button type="button" class="btn qt-line qt-sticky-btn" @click="shareLine(current)">ส่งทาง LINE</button>
            </template>
            <button
              v-else-if="!isExecutive"
              type="button"
              class="btn primary qt-sticky-btn"
              @click="openCreate(current)"
            >
              📋 ทำซ้ำใบนี้
            </button>
            <button type="button" class="btn qt-sticky-btn" @click="printDoc">🖨 พิมพ์ / PDF</button>
            <button type="button" class="btn qt-sticky-more" aria-label="คำสั่งเพิ่มเติม" @click="moreSheetOpen = true">
              ⋯
            </button>
          </div>
        </template>
      </div>

      <!-- More Actions MobileBottomSheet -->
      <MobileBottomSheet
        :open="moreSheetOpen"
        :title="current ? `จัดการ ${current.quote_no}` : 'คำสั่งเพิ่มเติม'"
        @close="moreSheetOpen = false"
      >
        <div v-if="current" class="qt-more-sheet-list">
          <button
            v-if="current.status === 'active' && current.can_send_line && !isExecutive"
            type="button"
            class="btn qt-line-oa-btn qt-sheet-action"
            :disabled="sending"
            @click="
              moreSheetOpen = false;
              sendLine();
            "
          >
            {{ sending ? 'กำลังส่ง…' : '💬 ส่งเข้าแชทร้าน (LINE OA)' }}
          </button>

          <button
            v-if="current.status === 'active'"
            type="button"
            class="btn light qt-sheet-action"
            @click="
              moreSheetOpen = false;
              copyLink(current);
            "
          >
            🔗 คัดลอกลิงก์ใบเสนอราคา
          </button>

          <button
            v-if="!isExecutive"
            type="button"
            class="btn light qt-sheet-action"
            @click="
              moreSheetOpen = false;
              openCreate(current);
            "
          >
            📋 ทำซ้ำใบนี้
          </button>

          <a
            v-if="current.status === 'active'"
            class="btn qt-sheet-action"
            :href="`${current.share_url}?size=80`"
            target="_blank"
            rel="noopener"
            @click="moreSheetOpen = false"
          >
            🧾 เปิดหน้า 80mm
          </a>
          <button
            v-else
            type="button"
            class="btn qt-sheet-action"
            @click="
              moreSheetOpen = false;
              previewMode = 'receipt80';
            "
          >
            🧾 ดูตัวอย่าง 80mm
          </button>

          <button
            v-if="current.status === 'active' && !isExecutive"
            type="button"
            class="btn danger qt-sheet-action"
            @click="
              moreSheetOpen = false;
              revoke();
            "
          >
            ✕ ยกเลิกใบเสนอราคา
          </button>
        </div>
      </MobileBottomSheet>
    </template>

    <!-- ================= Mobile-First Quotation Builder ================= -->
    <QuotationBuilderSheet
      :open="builderOpen"
      :initial-data="builderInitial"
      @close="builderOpen = false"
      @saved="handleBuilderSaved"
    />
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useQuery } from '@tanstack/vue-query';
import DocumentHeading from '../components/DocumentHeading.vue';
import QuotationBuilderSheet from '../components/QuotationBuilderSheet.vue';
import MobileBottomSheet from '../../../shared/components/MobileBottomSheet.vue';
import SkeletonBlock from '../../../shared/components/SkeletonBlock.vue';
import { askConfirm, toast } from '../../../shared/composables/useUiStore.js';
import { crmGet, crmMutate, isExecutive, money } from '../composables/useCrmSession.js';

const route = useRoute();
const router = useRouter();

/* ---------------- List ---------------- */
const listFilter = ref('');
const appliedListSearch = ref('');
const statusFilter = ref('');
let listSearchTimer = null;

watch(listFilter, (val) => {
  clearTimeout(listSearchTimer);
  const trimmed = val.trim();
  if (trimmed === appliedListSearch.value) return;
  listSearchTimer = setTimeout(() => {
    appliedListSearch.value = trimmed;
  }, 280);
});

const {
  data: listData,
  isLoading: listLoading,
  refetch,
} = useQuery({
  queryKey: computed(() => ['crm', 'quotations', appliedListSearch.value]),
  queryFn: ({ signal, queryKey: [, , q] }) => {
    const url = q ? `/quotations?q=${encodeURIComponent(q)}` : '/quotations';
    return crmGet(url, { signal });
  },
  placeholderData: (prev) => prev,
});

const allQuotes = computed(() => listData.value?.quotations || []);

const localSearchedQuotes = computed(() => {
  const term = listFilter.value.trim().toLowerCase();
  if (!term) return allQuotes.value;
  return allQuotes.value.filter((q) =>
    `${q.quote_no || ''} ${q.customer_name || ''} ${q.customer_phone || ''}`.toLowerCase().includes(term)
  );
});

const statusCounts = computed(() => {
  const counts = { all: 0, active: 0, expired: 0, revoked: 0 };
  for (const q of localSearchedQuotes.value) {
    counts.all += 1;
    if (counts[q.status] != null) counts[q.status] += 1;
  }
  return counts;
});

const statusTabs = computed(() => [
  { value: '', label: 'ทั้งหมด', count: statusCounts.value.all },
  { value: 'active', label: 'ใช้งาน', count: statusCounts.value.active },
  { value: 'expired', label: 'หมดอายุ', count: statusCounts.value.expired },
  { value: 'revoked', label: 'ยกเลิก', count: statusCounts.value.revoked },
]);

const filteredQuotes = computed(() =>
  statusFilter.value
    ? localSearchedQuotes.value.filter((q) => q.status === statusFilter.value)
    : localSearchedQuotes.value
);

function clearListSearch() {
  listFilter.value = '';
  appliedListSearch.value = '';
}

function resetListFilters() {
  clearListSearch();
  statusFilter.value = '';
}

function openQuote(id) {
  router.push({ name: 'quotations', query: { id } });
}

function goBackToList() {
  router.push({ name: 'quotations' });
}

/* ---------------- Detail / Preview ---------------- */
const current = ref(null);
const sending = ref(false);
const moreSheetOpen = ref(false);
const previewMode = ref('items');
const docFrame = ref(null);
const receiptFrame = ref(null);
const frameHeight = ref('1080px');
const receiptHeight = ref('620px');
const pendingPrint = ref(false);

function setDefaultPreviewMode() {
  if (typeof window !== 'undefined' && window.innerWidth <= 800) {
    previewMode.value = 'items';
  } else {
    previewMode.value = 'a4';
  }
}

watch(
  () => route.query.id,
  async (id, prevId) => {
    moreSheetOpen.value = false;
    pendingPrint.value = false;
    if (!id) return;
    if (!prevId || String(prevId) !== String(id)) {
      setDefaultPreviewMode();
    }
    if (current.value?.id !== Number(id)) current.value = null;
    try {
      const fresh = await crmGet(`/quotations/${id}`);
      if (String(route.query.id) === String(id)) {
        current.value = fresh;
      }
    } catch (e) {
      toast.error('เปิดใบเสนอราคาไม่สำเร็จ', e);
      router.replace({ name: 'quotations' });
    }
  },
  { immediate: true }
);

function embedUrlOf(q, size = '') {
  if (!q) return '';
  let base = q.embed_url || '';
  if (!base && q.share_url) {
    try {
      const u = new URL(q.share_url, window.location.origin);
      base = `${u.pathname}?embed=1`;
    } catch {
      base = q.share_url;
    }
  }
  if (!base) return '';
  if (!size) return base;
  return `${base}${base.includes('?') ? '&' : '?'}size=${encodeURIComponent(size)}`;
}

function fitIframeHeight(frameEl, heightRef, fallback) {
  try {
    const doc = frameEl?.contentDocument;
    if (doc?.documentElement?.scrollHeight) {
      heightRef.value = `${Math.max(400, doc.documentElement.scrollHeight + 8)}px`;
    }
  } catch {
    heightRef.value = fallback;
  }
}

function fitAllFrames() {
  if (docFrame.value) fitIframeHeight(docFrame.value, frameHeight, '1080px');
  if (receiptFrame.value) fitIframeHeight(receiptFrame.value, receiptHeight, '620px');
}

function onDocFrameLoad() {
  fitIframeHeight(docFrame.value, frameHeight, '1080px');
  if (pendingPrint.value) {
    pendingPrint.value = false;
    triggerIframePrint(docFrame.value);
  }
}

function onReceiptFrameLoad() {
  fitIframeHeight(receiptFrame.value, receiptHeight, '620px');
  if (pendingPrint.value) {
    pendingPrint.value = false;
    triggerIframePrint(receiptFrame.value);
  }
}

onMounted(() => {
  window.addEventListener('resize', fitAllFrames);
});
onBeforeUnmount(() => {
  clearTimeout(listSearchTimer);
  window.removeEventListener('resize', fitAllFrames);
});

function triggerIframePrint(frameEl) {
  try {
    if (frameEl?.contentWindow) {
      frameEl.contentWindow.focus();
      frameEl.contentWindow.print();
      return;
    }
  } catch {
    // Fallback below.
  }
  if (current.value?.share_url) {
    window.open(current.value.share_url, '_blank', 'noopener');
  }
}

function printDoc() {
  if (!current.value) return;
  if (previewMode.value === 'receipt80' && receiptFrame.value?.contentWindow) {
    triggerIframePrint(receiptFrame.value);
    return;
  }
  if (previewMode.value === 'a4' && docFrame.value?.contentWindow) {
    triggerIframePrint(docFrame.value);
    return;
  }
  pendingPrint.value = true;
  previewMode.value = 'a4';
}

const isPhone = /Android|iPhone|iPad|iPod/i.test(navigator.userAgent);

async function shareLine(q) {
  if (!q) return;
  const text = `ใบเสนอราคา ${q.quote_no}\n${q.customer_name}\nยอดรวม ฿${money(q.total)}\n${q.share_url}`;
  if (isPhone) {
    window.location.href = `https://line.me/R/share?text=${encodeURIComponent(text)}`;
    return;
  }
  try {
    await navigator.clipboard.writeText(text);
    toast.success('คัดลอกข้อความแล้ว', 'กำลังเปิด LINE เลือกแชทลูกค้า แล้วกด ⌘V (Mac) หรือ Ctrl+V (Windows) เพื่อวาง');
  } catch {
    toast.info('คัดลอกข้อความนี้ไปวางใน LINE', text);
  }
  window.location.href = 'line://';
}

async function copyLink(q) {
  if (!q?.share_url) return;
  try {
    await navigator.clipboard.writeText(q.share_url);
    toast.success('คัดลอกลิงก์แล้ว');
  } catch {
    toast.info('ลิงก์ใบเสนอราคา', q.share_url);
  }
}

async function sendLine() {
  if (!current.value) return;
  sending.value = true;
  try {
    await crmMutate(`/quotations/${current.value.id}/send-line`, 'POST');
    toast.success('ส่งเข้าแชท LINE ของร้านแล้ว');
  } catch (e) {
    toast.error('ส่งไม่สำเร็จ', e);
  } finally {
    sending.value = false;
  }
}

async function revoke() {
  if (!current.value) return;
  const ok = await askConfirm({
    title: `ยกเลิกใบเสนอราคา ${current.value.quote_no}?`,
    message: 'ลูกค้าจะเปิดลิงก์ใบนี้ไม่ได้อีก',
    confirmLabel: 'ยกเลิกใบนี้',
    tone: 'danger',
  });
  if (!ok) return;
  try {
    await crmMutate(`/quotations/${current.value.id}/revoke`, 'POST');
    current.value = { ...current.value, status: 'revoked' };
    refetch();
    toast.success(`ยกเลิกใบเสนอราคา ${current.value.quote_no} แล้ว`);
  } catch (e) {
    toast.error('ยกเลิกไม่สำเร็จ', e);
  }
}

/* ---------------- Builder & Deep Links ---------------- */
const builderOpen = ref(false);
const builderInitial = ref(null);

function openCreate(source = null) {
  if (isExecutive.value) return;
  builderInitial.value = source ? { ...source } : null;
  builderOpen.value = true;
}

function handleBuilderSaved(saved) {
  builderOpen.value = false;
  builderInitial.value = null;
  current.value = saved;
  refetch();
  router.push({ name: 'quotations', query: { id: saved.id } });
}

watch(
  () => [
    route.query.create,
    route.query.erp_customer_id,
    route.query.walk_in_name,
    route.query.phone,
    route.query.address,
    route.query.duplicate,
  ],
  async ([createFlag, erpCustomerId, walkInName, phone, address, duplicateId]) => {
    if (!createFlag && !duplicateId) return;
    if (isExecutive.value) {
      toast.warning('บัญชีผู้บริหารเป็นโหมดดูข้อมูลอย่างเดียว');
      router.replace({ name: 'quotations' });
      return;
    }

    if (duplicateId) {
      try {
        const src = await crmGet(`/quotations/${duplicateId}`);
        openCreate(src);
      } catch (e) {
        toast.error('ดึงข้อมูลใบเสนอราคาเดิมไม่สำเร็จ', e);
      } finally {
        router.replace({ name: 'quotations' });
      }
      return;
    }

    const prefill = {
      walk_in_name: walkInName ? String(walkInName) : '',
      customer_phone: phone ? String(phone) : '',
      customer_address: address ? String(address) : '',
    };

    if (erpCustomerId) {
      try {
        const detail = await crmGet(`/customers/${erpCustomerId}`);
        const c = detail?.customer;
        if (c?.id) {
          prefill.erp_customer_id = c.id;
          prefill.erp_customer_code = c.erp_customer_code || '';
          prefill.customer_name = c.customer_name || '';
          prefill.walk_in_name = '';
          prefill.customer_phone = prefill.customer_phone || c.phone || '';
          prefill.customer_address = prefill.customer_address || c.address || '';
          prefill.province = c.province || '';
        }
      } catch {
        // Keep query-string fallback cleanly if customer detail fails.
      }
    }

    openCreate(prefill);
    router.replace({ name: 'quotations' });
  },
  { immediate: true }
);

/* ---------------- Formatting ---------------- */
const cleanPhone = (p) => String(p || '').replace(/[^+\d]/g, '');
const statusLabel = (s) => ({ active: 'ใช้งาน', expired: 'หมดอายุ', revoked: 'ยกเลิก' })[s] || s;
const thaiDate = (d) =>
  d ? new Date(d).toLocaleDateString('th-TH', { day: 'numeric', month: 'short', year: '2-digit' }) : '-';
const thaiDateLong = (d) =>
  d ? new Date(d).toLocaleDateString('th-TH', { day: 'numeric', month: 'short', year: 'numeric' }) : '-';
const hhmm = (d) => (d ? new Date(d).toLocaleTimeString('th-TH', { hour: '2-digit', minute: '2-digit' }) : '');
const fmtQty = (v) => {
  const n = Number(v);
  if (!Number.isFinite(n)) return '0';
  return Number.isInteger(n) ? String(n) : n.toFixed(3).replace(/\.?0+$/, '');
};
</script>

<style scoped>
.qt-page {
  display: grid;
  gap: 14px;
}

.r {
  text-align: right;
}

.nowrap {
  white-space: nowrap;
}

.qt-dim {
  color: var(--muted);
  font-size: 12.5px;
}

.qt-late {
  color: var(--red);
}

.qt-green {
  background: linear-gradient(135deg, #1aa36f, #168a65);
  border-color: #168a65;
  color: #ffffff;
  font-weight: 700;
  min-height: 44px;
}

.qt-green:hover:not(:disabled) {
  background: linear-gradient(135deg, #168a65, #11704f);
  border-color: #11704f;
  color: #ffffff;
}

.qt-create-btn {
  min-height: 44px;
  padding: 8px 18px;
}

.qt-code {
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

.qt-code-lg {
  font-size: 13.5px;
  padding: 4px 10px;
}

.qt-badge {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  border-radius: 999px;
  padding: 4px 10px;
  font-size: 12px;
  font-weight: 700;
  white-space: nowrap;
}

.qt-badge::before {
  content: '';
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: currentColor;
}

.qt-badge.active {
  background: #e7f6ee;
  color: #168a65;
}

.qt-badge.expired {
  background: #f1f5f9;
  color: #64748b;
}

.qt-badge.revoked {
  background: #fdecec;
  color: #c0392b;
}

/* ---------- Toolbar (Tabs + Search) ---------- */
.qt-toolbar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
}

.qt-seg {
  min-width: 0;
}

.qt-seg > .btn {
  min-height: 44px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 5px;
}

.qt-tab-cnt {
  font-size: 11.5px;
  font-weight: 700;
  padding: 1px 6px;
  border-radius: 999px;
  background: rgba(15, 23, 42, 0.08);
}

.qt-search-pill {
  flex: 1 1 260px;
  max-width: 380px;
}

.qt-search-pill .qt-search-input {
  min-height: 44px;
  font-size: 16px;
  padding: 9px 48px 9px 38px;
}

.qt-search-input::-webkit-search-cancel-button {
  -webkit-appearance: none;
  appearance: none;
}

.qt-search-clear {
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
}

.qt-search-clear span {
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

.qt-empty-card {
  padding: 20px;
  text-align: center;
  display: grid;
  justify-items: center;
  gap: 8px;
}

.qt-reset-btn {
  min-height: 44px;
}

/* ---------- Mobile List Cards ---------- */
.qt-mob-list {
  display: none;
  gap: 10px;
}

.qt-mob-card {
  padding: 12px 14px;
  display: grid;
  gap: 7px;
  cursor: pointer;
}

.qt-mob-row1 {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 10px;
}

.qt-mob-cust {
  font-size: 15px;
  font-weight: 700;
  line-height: 1.35;
  color: #0f172a;
  overflow-wrap: anywhere;
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
  overflow: hidden;
}

.qt-mob-total {
  font-size: 16px;
  font-weight: 800;
  color: #0369a1;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
  flex-shrink: 0;
}

.qt-mob-row2 {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.qt-mob-date {
  font-size: 12.5px;
  color: var(--muted);
  margin-right: auto;
}

.qt-mob-row3 {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding-top: 6px;
  border-top: 1px solid #f1f5f9;
}

.qt-mob-meta {
  font-size: 12.5px;
  color: var(--muted);
}

.qt-mob-quick-icons {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-shrink: 0;
}

.qt-mini-action {
  min-height: 44px;
  min-width: 52px;
  padding: 6px 12px;
  border-radius: 10px;
  border: 1px solid #cbd5e1;
  background: #f8fafc;
  color: #334155;
  font-size: 12.5px;
  font-weight: 700;
}

.qt-mini-action.line {
  background: #ecfdf5;
  border-color: #86efac;
  color: #15803d;
}

/* ---------- Desktop Table ---------- */
.qt-table-card {
  overflow: hidden;
}

.qt-table tbody tr {
  cursor: pointer;
}

.qt-no {
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  font-weight: 700;
  color: #0369a1;
  white-space: nowrap;
}

.qt-cust-cell {
  white-space: normal;
  min-width: 190px;
}

.qt-sub-phone {
  display: block;
}

.qt-amt {
  font-weight: 700;
  color: #0f172a;
  white-space: nowrap;
}

.qt-sm {
  min-height: 36px;
  padding: 6px 12px;
  font-size: 13px;
}

/* ---------- Detail View ---------- */
.qt-detail {
  display: grid;
  gap: 12px;
}

.qt-desktop-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
}

.qt-desktop-actions .btn {
  min-height: 44px;
}

.qt-push {
  margin-left: auto;
}

.qt-line {
  background: #06c755;
  border-color: #06c755;
  color: #ffffff;
  font-weight: 700;
}

.qt-line:hover:not(:disabled) {
  background: #05b04b;
  border-color: #05b04b;
  color: #ffffff;
}

.qt-line-oa-btn {
  background: #0369a1;
  border-color: #0369a1;
  color: #ffffff;
  font-weight: 700;
}

.qt-line-oa-btn:hover:not(:disabled) {
  background: #075985;
  border-color: #075985;
  color: #ffffff;
}

.qt-hero {
  padding: 16px;
  display: grid;
  gap: 12px;
}

.qt-hero-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  flex-wrap: wrap;
}

.qt-hero-badges {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.qt-mob-back-pill {
  display: none;
  min-height: 44px;
  padding: 8px 12px;
  font-size: 13.5px;
}

.qt-hero-total-wrap {
  text-align: right;
  margin-left: auto;
}

.qt-hero-total-wrap small {
  display: block;
  font-size: 11.5px;
}

.qt-hero-total {
  font-size: 22px;
  font-weight: 800;
  color: #0369a1;
  font-variant-numeric: tabular-nums;
}

.qt-hero-customer h2 {
  margin: 0;
  font-size: 18px;
  line-height: 1.35;
  overflow-wrap: anywhere;
}

.qt-hero-sub {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
  margin-top: 4px;
  font-size: 13px;
}

.qt-hero-contacts {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.qt-tel-btn,
.qt-hero-contacts .qt-line-oa-btn {
  min-height: 44px;
  padding: 8px 14px;
}

.qt-seen {
  margin: 0;
  font-size: 13px;
  color: var(--muted);
}

.qt-hero-vat {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(110px, 1fr));
  gap: 8px;
  padding: 10px 12px;
  border-radius: 12px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  font-variant-numeric: tabular-nums;
}

.qt-hero-vat span {
  display: block;
  font-size: 11.5px;
  color: var(--muted);
}

.qt-hero-vat b {
  font-size: 14px;
  color: #0f172a;
}

/* Mobile Detail Items */
.qt-detail-items-wrap {
  display: grid;
  gap: 10px;
}

.qt-detail-item {
  padding: 12px 14px;
  display: grid;
  gap: 6px;
}

.qt-detail-item-top {
  display: flex;
  align-items: flex-start;
  gap: 10px;
}

.qt-line-no {
  font-size: 12px;
  font-weight: 800;
  color: #64748b;
  background: #f1f5f9;
  border-radius: 6px;
  padding: 2px 7px;
  flex-shrink: 0;
}

.qt-detail-item-title {
  flex: 1;
  min-width: 0;
  display: grid;
  gap: 4px;
  justify-items: start;
}

.qt-detail-item-title strong {
  font-size: 14.5px;
  line-height: 1.38;
  overflow-wrap: anywhere;
}

.qt-detail-item-amt {
  font-size: 15.5px;
  font-weight: 800;
  color: #0f172a;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.qt-detail-item-meta {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  font-size: 13px;
  color: var(--muted);
  font-variant-numeric: tabular-nums;
}

.qt-detail-summary {
  padding: 14px;
  display: grid;
  gap: 10px;
}

.qt-baht-text {
  background: #eff6ff;
  color: #0369a1;
  border-radius: 10px;
  padding: 8px 12px;
  font-size: 13.5px;
  font-weight: 700;
  text-align: center;
}

.qt-note-box p {
  margin: 4px 0 0;
  font-size: 13.5px;
  white-space: pre-wrap;
}

.qt-summary-rows {
  display: grid;
  gap: 6px;
  font-size: 13.5px;
  font-variant-numeric: tabular-nums;
}

.qt-summary-rows > div {
  display: flex;
  justify-content: space-between;
  gap: 10px;
}

.qt-summary-rows > div.grand {
  border-top: 1.5px solid #cbd5e1;
  padding-top: 8px;
  margin-top: 2px;
  font-size: 16px;
  color: #0369a1;
}

/* A4 / 80mm Frames */
.qt-frame-shell {
  width: 100%;
  max-width: 100%;
  overflow: hidden;
  border-radius: 14px;
  border: 1px solid var(--border);
  background: #e5e7eb;
}

.qt-receipt-shell {
  display: flex;
  justify-content: center;
  padding: 10px;
}

.qt-paper {
  display: block;
  width: 100%;
  min-height: 520px;
  border: 0;
  background: #e5e7eb;
}

.qt-paper-80 {
  width: min(360px, 100%);
  border-radius: 10px;
  background: #ffffff;
}

/* Sticky Mobile Action Bar */
.qt-sticky-bar {
  display: none;
  position: fixed;
  left: 0;
  right: 0;
  bottom: calc(var(--bottom-nav-h) + env(safe-area-inset-bottom, 0px));
  z-index: 35;
  background: rgba(255, 255, 255, 0.96);
  backdrop-filter: blur(14px);
  -webkit-backdrop-filter: blur(14px);
  border-top: 1px solid #cbd5e1;
  box-shadow: 0 -6px 24px rgba(15, 23, 42, 0.1);
  padding: 8px 12px;
  align-items: center;
  gap: 6px;
}

.qt-sticky-btn {
  flex: 1 1 0;
  min-width: 0;
  min-height: 44px;
  padding: 8px 8px;
  font-size: 13px;
  white-space: nowrap;
}

.qt-sticky-more {
  width: 44px;
  min-width: 44px;
  min-height: 44px;
  padding: 0;
  font-size: 18px;
  font-weight: 800;
  flex: 0 0 44px;
}

.qt-more-sheet-list {
  display: grid;
  gap: 8px;
}

.qt-sheet-action {
  width: 100%;
  min-height: 48px;
  justify-content: flex-start;
  padding: 10px 16px;
  font-size: 15px;
}

@media (max-width: 800px) {
  .qt-desktop-actions {
    display: none;
  }

  .qt-mob-list {
    display: grid;
  }

  .qt-mob-back-pill {
    display: inline-flex;
  }

  .qt-search-pill {
    max-width: none;
    flex: 1 1 100%;
  }

  .qt-seg {
    width: 100%;
  }

  .qt-seg > .btn {
    min-height: 44px;
    font-size: 12.5px;
    padding: 8px 6px;
  }

  .qt-detail {
    padding-bottom: 68px;
  }

  .qt-sticky-bar {
    display: flex;
  }
}
</style>
