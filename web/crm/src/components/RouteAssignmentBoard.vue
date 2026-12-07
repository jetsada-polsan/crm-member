<template>
  <div class="ra">
    <div class="ra-head">
      <div>
        <h3>สาย ↔ เซลล์ ออกตลาด</h3>
        <p v-if="kind === 'reservation'">
          สายรถใบจอง (Bxx): ระบบดูใบจอง {{ data?.lookback_days || 90 }} วันล่าสุดว่าใครเปิดใบจองในสายไหน แล้วเสนอให้
          ร้านที่มีใบจองในสายจะเข้าแผนออกตลาดของเซลล์ที่ผูก
        </p>
        <p v-else>
          สายการขายในทะเบียนลูกหนี้ Bplus (เช่น 02 สายตระการ): ระบบดูว่าลูกหนี้ในสายเป็นของเซลล์คนไหนมากที่สุดแล้วเสนอให้
          ทุกร้านในสาย รวมร้านที่ยังไม่มีรหัสเซลล์ จะเข้าแผนออกตลาดของเซลล์ที่ผูก
        </p>
        <p class="ra-note">ผูกสายใช้กับแผนออกตลาดและบันทึกเข้าพบเท่านั้น ยอดบิลและยอดขายยังเห็นเฉพาะร้านที่เป็นของตัวเอง</p>
        <div class="ra-kinds">
          <button type="button" :class="{ on: kind === 'reservation' }" @click="setKind('reservation')">
            สายรถใบจอง ({{ (data?.routes || []).length }})
          </button>
          <button type="button" :class="{ on: kind === 'sales' }" @click="setKind('sales')">
            สายการขาย Bplus ({{ (data?.sales_routes || []).length }})
          </button>
        </div>
      </div>
      <button v-if="canEdit && pendingSuggestions.length" type="button" class="btn ra-accept-all" :disabled="busy" @click="acceptAll">
        ยืนยันตามที่ระบบเสนอ ({{ pendingSuggestions.length }} สาย)
      </button>
    </div>

    <div class="ra-stats">
      <button
        v-for="s in statCards"
        :key="s.key"
        type="button"
        :class="['ra-stat', s.key, { on: filter === s.key }]"
        @click="filter = filter === s.key ? '' : s.key"
      >
        <b>{{ s.count }}</b><span>{{ s.label }}</span>
      </button>
    </div>

    <div v-if="isLoading" class="ra-empty">กำลังวิเคราะห์ใบจอง…</div>
    <div v-else-if="!shown.length" class="ra-empty">ไม่มีสายในกลุ่มนี้</div>
    <div v-else class="ra-grid">
      <article v-for="r in shown" :key="r.doc_type" :class="['ra-card', r.status]">
        <header>
          <span class="ra-route">{{ r.kind === 'sales' ? r.route_code : r.doc_type }}</span>
          <span v-if="r.kind === 'sales'" class="ra-name">{{ r.label }}</span>
          <span :class="['ra-pill', r.status]">{{ statusLabel[r.status] }}</span>
          <small v-if="r.kind === 'sales'">{{ fmt(r.customer_count) }} ร้าน</small>
          <small v-else>{{ fmt(r.customer_count) }} ร้าน · {{ fmt(r.doc_count) }} ใบจอง</small>
        </header>

        <div class="ra-bars">
          <div v-for="p in r.salespeople.slice(0, 3)" :key="p.code || 'none'" class="ra-bar">
            <div class="ra-bar-label">
              <span
                ><b>{{ p.code || '—' }}</b> {{ p.name }}</span
              >
              <span>{{ pct(p.share) }}</span>
            </div>
            <div class="ra-track"><i :style="{ width: pct(p.share) }" :class="{ none: !p.code }"></i></div>
          </div>
        </div>

        <footer>
          <div class="ra-who">
            <template v-if="r.assigned_staff.length">
              <span class="ra-label">ผูกแล้ว</span>
              <span v-for="s in r.assigned_staff" :key="s.id" class="ra-chip ok">{{ s.name }}</span>
            </template>
            <template v-else-if="r.suggested_staff">
              <span class="ra-label">ระบบเสนอ</span>
              <span class="ra-chip hint">{{ r.suggested_staff.name }}</span>
            </template>
            <span v-else-if="r.top_salesperson && !r.top_salesperson.staff.length" class="ra-label warn">
              เซลล์ {{ r.top_salesperson.code }} ยังไม่มีบัญชีในระบบ
            </span>
            <span v-else class="ra-label warn">หลายคนใช้ร่วมกัน เลือกเอง</span>
          </div>
          <div v-if="canEdit" class="ra-actions">
            <button
              v-if="r.suggested_staff && r.status !== 'confirmed'"
              type="button"
              class="btn ra-ok"
              :disabled="busy"
              @click="save(r, [r.suggested_staff.id])"
            >
              ✓ ยืนยัน
            </button>
            <button type="button" class="btn ra-edit" :disabled="busy" @click="openEdit(r)">แก้</button>
          </div>
        </footer>
      </article>
    </div>

    <BaseModal v-if="editing" :title="`ผูก${routeTitle(editing)}กับเซลล์`" @close="editing = null">
      <p class="ra-modal-hint">เลือกได้มากกว่า 1 คน กรณีสายที่วิ่งร่วมกันหรือมีคนแทน</p>
      <input v-model="staffSearch" class="input ra-search" type="search" placeholder="ค้นหาชื่อหรือรหัสเซลล์" />
      <div class="ra-staff-list">
        <label v-for="s in staffOptions" :key="s.id" class="ra-staff">
          <input v-model="picked" type="checkbox" :value="s.id" />
          <span
            ><b>{{ s.name }}</b> <small v-if="s.salesperson_code">รหัส {{ s.salesperson_code }}</small></span
          >
          <small v-if="shareFor(s)" class="ra-share">
            {{ shareFor(s) }} {{ editing.kind === 'sales' ? 'ของลูกหนี้สายนี้' : 'ของใบจองสายนี้' }}
          </small>
        </label>
      </div>
      <template #footer>
        <button type="button" class="btn" @click="editing = null">ยกเลิก</button>
        <button type="button" class="btn ra-ok" :disabled="busy" @click="save(editing, picked, true)">บันทึก</button>
      </template>
    </BaseModal>
  </div>
</template>

<script setup>
import { computed, ref } from 'vue';
import { useQuery, useQueryClient } from '@tanstack/vue-query';
import BaseModal from '../../../shared/components/BaseModal.vue';
import { toast } from '../../../shared/composables/useUiStore.js';
import { crmGet, crmMutate } from '../composables/useCrmSession.js';

defineProps({ canEdit: { type: Boolean, default: false } });

const queryClient = useQueryClient();
const { data, isLoading } = useQuery({
  queryKey: ['crm-route-assignments'],
  queryFn: ({ signal }) => crmGet('/settings/route-assignments', { signal }),
});

const statusLabel = {
  confirmed: 'ยืนยันแล้ว',
  suggested: 'รอยืนยัน',
  mismatch: 'ผูกไม่ตรงกับข้อมูล',
  shared: 'ใช้ร่วมกัน',
  no_salesperson: 'ไม่มีรหัสเซลล์',
};
const filter = ref('');
const kind = ref('reservation');
function setKind(k) {
  kind.value = k;
  filter.value = '';
}
const routes = computed(() => (kind.value === 'sales' ? data.value?.sales_routes : data.value?.routes) || []);
const routeTitle = (r) => (r.kind === 'sales' ? `สายการขาย ${r.route_code} ${r.label}` : `สายรถ ${r.doc_type}`);
const assignUrl = (r) =>
  r.kind === 'sales' ? `/settings/sales-route-assignments/${r.route_code}` : `/settings/route-assignments/${r.doc_type}`;
const statCards = computed(() =>
  [
    { key: 'suggested', label: 'รอยืนยัน' },
    { key: 'confirmed', label: 'ยืนยันแล้ว' },
    { key: 'mismatch', label: 'ผูกไม่ตรง' },
    { key: 'shared', label: 'ใช้ร่วม / ไม่ชัด' },
  ].map((s) => ({
    ...s,
    count: routes.value.filter((r) => (s.key === 'shared' ? ['shared', 'no_salesperson'].includes(r.status) : r.status === s.key)).length,
  }))
);
const shown = computed(() =>
  routes.value.filter((r) =>
    !filter.value ? true : filter.value === 'shared' ? ['shared', 'no_salesperson'].includes(r.status) : r.status === filter.value
  )
);
const pendingSuggestions = computed(() => routes.value.filter((r) => r.status === 'suggested' && r.suggested_staff));

const fmt = (n) => Number(n || 0).toLocaleString('th-TH');
const pct = (n) => `${Math.round(Number(n || 0) * 100)}%`;

const busy = ref(false);
async function save(route, staffIds, close = false) {
  busy.value = true;
  try {
    const fresh = await crmMutate(assignUrl(route), 'PUT', { staff_ids: staffIds });
    queryClient.setQueryData(['crm-route-assignments'], fresh);
    queryClient.invalidateQueries({ queryKey: ['crm', 'settings-overview'] });
    toast.success(`บันทึก${routeTitle(route)}แล้ว`);
    if (close) editing.value = null;
  } catch (e) {
    toast.error('บันทึกไม่สำเร็จ', e);
  } finally {
    busy.value = false;
  }
}
async function acceptAll() {
  busy.value = true;
  try {
    let fresh = null;
    for (const r of pendingSuggestions.value) {
      fresh = await crmMutate(assignUrl(r), 'PUT', { staff_ids: [r.suggested_staff.id] });
    }
    if (fresh) {
      queryClient.setQueryData(['crm-route-assignments'], fresh);
      queryClient.invalidateQueries({ queryKey: ['crm', 'settings-overview'] });
    }
    toast.success('ยืนยันสายตามที่ระบบเสนอแล้ว');
  } catch (e) {
    toast.error('ยืนยันไม่ครบ', e);
  } finally {
    busy.value = false;
  }
}

const editing = ref(null);
const picked = ref([]);
const staffSearch = ref('');
function openEdit(r) {
  editing.value = r;
  picked.value = r.assigned_staff.length ? r.assigned_staff.map((s) => s.id) : r.suggested_staff ? [r.suggested_staff.id] : [];
  staffSearch.value = '';
}
const staffOptions = computed(() => {
  const term = staffSearch.value.trim().toLowerCase();
  const list = (data.value?.staff || []).filter(
    (s) => !term || `${s.name} ${s.salesperson_code || ''}`.toLowerCase().includes(term)
  );
  return [...list].sort((a, b) => (parseFloat(shareFor(b)) || 0) - (parseFloat(shareFor(a)) || 0));
});
function shareFor(s) {
  const p = editing.value?.salespeople.find((x) => x.code && x.code === s.salesperson_code);
  return p ? pct(p.share) : '';
}
</script>

<style scoped>
.ra {
  display: grid;
  gap: 14px;
}
.ra-head {
  display: flex;
  justify-content: space-between;
  gap: 16px;
  align-items: flex-start;
  flex-wrap: wrap;
}
.ra-head h3 {
  margin: 0;
  color: #1d3b52;
}
.ra-head p {
  margin: 4px 0 0;
  color: var(--muted);
  font-size: 13px;
  max-width: 720px;
}
.ra-accept-all,
.ra-ok {
  background: linear-gradient(135deg, #1aa36f, #168a65);
  border-color: #168a65;
  color: #fff;
  font-weight: 700;
  border-radius: 10px;
}
.ra-stats {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 10px;
}
.ra-stat {
  display: grid;
  gap: 2px;
  text-align: left;
  padding: 12px 14px;
  border-radius: 14px;
  border: 1px solid #dbe7ef;
  background: #fff;
  font: inherit;
  cursor: pointer;
  border-left: 4px solid var(--c);
}
.ra-stat b {
  font-size: 24px;
  color: var(--c);
}
.ra-stat span {
  font-size: 13px;
  color: var(--muted);
}
.ra-stat.on {
  background: #f3f9fd;
  box-shadow: 0 0 0 2px var(--c);
}
.suggested {
  --c: #d97706;
}
.confirmed {
  --c: #168a65;
}
.mismatch {
  --c: #c0392b;
}
.shared,
.no_salesperson {
  --c: #64748b;
}
.ra-empty {
  padding: 40px;
  text-align: center;
  color: var(--muted);
}
.ra-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
  gap: 12px;
}
.ra-card {
  display: grid;
  gap: 12px;
  padding: 14px;
  border-radius: 16px;
  background: #fff;
  border: 1px solid #dbe7ef;
  border-top: 4px solid var(--c);
  box-shadow: 0 6px 18px rgba(21, 133, 192, 0.05);
}
.ra-card header {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}
.ra-card header small {
  margin-left: auto;
  color: var(--muted);
  font-size: 12px;
}
.ra-route {
  font-family: ui-monospace, Consolas, monospace;
  font-weight: 800;
  font-size: 18px;
  color: #1d3b52;
}
.ra-pill {
  font-size: 11.5px;
  font-weight: 700;
  padding: 2px 9px;
  border-radius: 999px;
  color: var(--c);
  background: color-mix(in srgb, var(--c) 12%, #fff);
}
.ra-bars {
  display: grid;
  gap: 8px;
}
.ra-bar-label {
  display: flex;
  justify-content: space-between;
  font-size: 12.5px;
  margin-bottom: 3px;
}
.ra-bar-label b {
  font-family: ui-monospace, Consolas, monospace;
  color: #1585c0;
}
.ra-track {
  height: 6px;
  border-radius: 6px;
  background: #eef3f7;
  overflow: hidden;
}
.ra-track i {
  display: block;
  height: 100%;
  border-radius: 6px;
  background: linear-gradient(90deg, #1585c0, #38b2e8);
}
.ra-track i.none {
  background: #cbd5e1;
}
.ra-card footer {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 8px;
  padding-top: 10px;
  border-top: 1px dashed #dbe7ef;
}
.ra-who {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
  align-items: center;
  min-width: 0;
}
.ra-label {
  font-size: 12px;
  color: var(--muted);
}
.ra-label.warn {
  color: #b45309;
}
.ra-chip {
  font-size: 12.5px;
  font-weight: 600;
  padding: 3px 9px;
  border-radius: 8px;
}
.ra-chip.ok {
  background: #e7f6ee;
  color: #168a65;
}
.ra-chip.hint {
  background: #fff4e0;
  color: #b45309;
  border: 1px dashed #f0c27a;
}
.ra-actions {
  display: flex;
  gap: 6px;
  flex-shrink: 0;
}
.ra-actions .btn {
  min-height: 34px;
  padding: 4px 12px;
  font-size: 13px;
}
.ra-edit {
  border-radius: 10px;
}
.ra-modal-hint {
  margin: 0 0 8px;
  color: var(--muted);
  font-size: 13px;
}
.ra-search {
  width: 100%;
  margin-bottom: 8px;
}
.ra-staff-list {
  display: grid;
  max-height: 50vh;
  overflow-y: auto;
  border: 1px solid #dbe7ef;
  border-radius: 12px;
}
.ra-staff {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 10px 12px;
  border-bottom: 1px solid #eef3f7;
  cursor: pointer;
}
.ra-staff:hover {
  background: #f7fbfe;
}
.ra-staff small {
  color: var(--muted);
}
.ra-share {
  margin-left: auto;
  color: #168a65 !important;
  font-weight: 600;
}
@media (max-width: 760px) {
  .ra-stats {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
.ra-note {
  color: #168a65 !important;
  font-weight: 600;
}
.ra-kinds {
  display: inline-flex;
  margin-top: 10px;
  padding: 4px;
  gap: 4px;
  background: #eef5fa;
  border-radius: 12px;
}
.ra-kinds button {
  border: 0;
  background: none;
  border-radius: 9px;
  padding: 7px 14px;
  font: inherit;
  font-size: 13.5px;
  font-weight: 600;
  color: #1d3b52;
  cursor: pointer;
}
.ra-kinds button.on {
  background: #fff;
  color: #1585c0;
  box-shadow: 0 1px 4px rgba(15, 23, 42, 0.12);
}
.ra-name {
  font-weight: 700;
  color: #1d3b52;
  font-size: 14px;
}
</style>
