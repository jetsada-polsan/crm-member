<template>
  <div class="customer-document">
    <DocumentHeading title="ทะเบียนลูกหนี้ ERP" english-title="Bplus Customer Register">
      <template #actions>
        <RouterLink v-if="isManager" to="/sync" class="btn">สถานะดึงข้อมูล ERP</RouterLink>
        <button type="button" class="btn primary" :disabled="isFetching" @click="refetch">รีเฟรช</button>
      </template>
    </DocumentHeading>

    <div class="card panel-pad customer-document-panel" style="margin-bottom: 16px">
      <div class="head-filter" style="margin-bottom: 0">
        <div class="search-input-wrap">
          <input
            v-model="searchRaw"
            type="search"
            aria-label="ค้นหาลูกหนี้ Bplus"
            placeholder="รหัสลูกหนี้ ชื่อร้าน จังหวัด หรือเบอร์โทร"
            @keydown.enter="applySearch"
          />
          <button
            v-if="searchRaw"
            type="button"
            class="search-clear-btn"
            aria-label="ล้างคำค้นหา"
            @click="
              searchRaw = '';
              search = '';
              page = 1;
            "
          >
            ✕
          </button>
        </div>
        <select v-model="erpStatus" aria-label="กรองตามประวัติซื้อ" @change="page = 1">
          <option value="all">ลูกค้า ERP ทั้งหมด</option>
          <option value="purchasing">มีบิลซื้อแล้ว</option>
          <option value="no_purchase">ยังไม่เคยเปิดบิล</option>
        </select>
        <select v-model.number="perPage" aria-label="จำนวนรายการต่อหน้า" @change="page = 1">
          <option :value="15">15 / หน้า</option>
          <option :value="25">25 / หน้า</option>
          <option :value="50">50 / หน้า</option>
        </select>
      </div>
    </div>

    <SkeletonBlock v-if="isLoading && !rows.length" variant="table" :rows="7" />
    <div v-else-if="isError" class="error" role="alert">
      โหลดทะเบียนลูกหนี้ Bplus ไม่สำเร็จ
      <button type="button" class="btn" :disabled="isFetching" @click="refetch">ลองอีกครั้ง</button>
    </div>

    <div v-else class="card customer-document-panel" :aria-busy="isFetching">
      <p v-if="isPlaceholderData" class="small muted panel-pad" role="status">กำลังโหลดตามตัวกรอง…</p>
      <div class="table-wrap desktop-table-only">
        <table class="table">
          <thead>
            <tr>
              <th>รหัสลูกหนี้ Bplus</th>
              <th>ชื่อร้านค้าใน Bplus</th>
              <th>จังหวัด / เบอร์โทร</th>
              <th>พนักงานขาย</th>
              <th>บิลขาย</th>
              <th>ยอดซื้อสุทธิก่อน VAT</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="c in rows" :key="c.id" style="cursor: pointer" @click="openDetailDrawer('erp', c.id)">
              <td>
                <b class="customer-account-code">{{ c.erp_customer_code }}</b>
              </td>
              <td>
                <b>{{ c.customer_name }}</b>
              </td>
              <td>{{ c.province || '—' }} · {{ c.phone || '—' }}</td>
              <td>{{ c.salesperson_name || c.salesperson_code || '—' }}</td>
              <td>{{ fmt(c.sale_invoice_count) }}</td>
              <td>
                <b>{{ fmt(c.total_sales_net) }} ฿</b>
              </td>
              <td>
                <div style="display: flex; gap: 6px">
                  <button type="button" class="btn light" @click.stop="openDetailDrawer('erp', c.id)">
                    ดูบิล/รายละเอียด
                  </button>
                  <button type="button" class="btn primary" @click.stop="openVisitWizard({ kind: 'erp', id: c.id })">
                    📸 เข้าพบ
                  </button>
                </div>
              </td>
            </tr>
            <tr v-if="!rows.length">
              <td colspan="7" class="placeholder">ไม่พบลูกค้า ERP ที่ตรงเงื่อนไข</td>
            </tr>
          </tbody>
        </table>
      </div>

      <div class="mob-cards panel-pad">
        <div v-for="c in rows" :key="`erp-m-${c.id}`" class="card mob-card" @click="openDetailDrawer('erp', c.id)">
          <div class="row-between-start">
            <strong style="min-width: 0; flex: 1 1 170px">{{ c.customer_name }}</strong>
            <b class="customer-account-code">{{ c.erp_customer_code }}</b>
          </div>
          <div class="small muted mt-sm">
            {{ c.province || '—' }} · โทร {{ c.phone || '—' }} · {{ fmt(c.sale_invoice_count) }} บิลขายจริง
          </div>
          <div class="small mt-sm">
            ยอดซื้อสุทธิ <b>{{ fmt(c.total_sales_net) }} ฿</b>
          </div>
          <div class="mob-card-actions">
            <button type="button" class="btn light" @click.stop="openDetailDrawer('erp', c.id)">ดูบิล/รายละเอียด</button>
            <button type="button" class="btn primary" @click.stop="openVisitWizard({ kind: 'erp', id: c.id })">
              📸 เข้าพบ
            </button>
          </div>
        </div>
        <div v-if="!rows.length" class="placeholder">ไม่พบลูกค้า ERP ที่ตรงเงื่อนไข</div>
      </div>

      <div class="pager">
        <span
          >แสดง {{ rows.length }} จาก {{ fmt(meta.total) }} รายการ (หน้า {{ meta.current_page }} /
          {{ meta.last_page }})</span
        >
        <div class="pager-btns">
          <button type="button" class="btn" :disabled="isPlaceholderData || meta.current_page <= 1" @click="page = meta.current_page - 1">← ก่อนหน้า</button>
          <button type="button" class="btn" :disabled="isPlaceholderData || meta.current_page >= meta.last_page" @click="page = meta.current_page + 1">ถัดไป →</button>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, ref, watch } from 'vue';
import { RouterLink } from 'vue-router';
import { keepPreviousData, useQuery } from '@tanstack/vue-query';
import SkeletonBlock from '../../../shared/components/SkeletonBlock.vue';
import DocumentHeading from '../components/DocumentHeading.vue';
import '../components/customer-document.css';
import { crmGet, fmt, isManager, openDetailDrawer, openVisitWizard } from '../composables/useCrmSession.js';

const searchRaw = ref('');
const search = ref('');
const erpStatus = ref('all');
const page = ref(1);
const perPage = ref(25);

function applySearch(event) {
  if (event?.isComposing || searchRaw.value.trim() === search.value) return;
  search.value = searchRaw.value.trim();
  page.value = 1;
}

watch(searchRaw, (_value, _previous, onCleanup) => {
  const timer = setTimeout(applySearch, 300);
  onCleanup(() => clearTimeout(timer));
});

const { data, isLoading, isFetching, isError, isPlaceholderData, refetch } = useQuery({
  queryKey: computed(() => [
    'crm',
    'erp-customers-page',
    { page: page.value, perPage: perPage.value, search: search.value, erpStatus: erpStatus.value },
  ]),
  queryFn: ({ signal, queryKey: [, , filters] }) => {
    const p = new URLSearchParams({
      paginate: '1',
      page: String(filters.page),
      per_page: String(filters.perPage),
      status: filters.erpStatus,
      sort: 'code_asc',
    });
    if (filters.search) p.set('q', filters.search);
    return crmGet(`/customers?${p.toString()}`, { signal });
  },
  placeholderData: keepPreviousData,
});

const rows = computed(() => data.value?.data || []);
const meta = computed(() => data.value?.meta || { current_page: 1, last_page: 1, total: 0 });
</script>
