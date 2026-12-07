<template>
  <div>
    <PageHeader
      title="โอกาสการขาย & ใบเสนอราคา"
      subtitle="ติดตามร้านใหม่ทีละขั้น ออกใบเสนอราคาสินค้า Bplus (พิมพ์/บันทึก PDF) และส่งคำขอเปิดรหัสลูกหนี้ ERP"
    >
      <template #primary>
        <button type="button" class="btn primary" @click="openQuickAdd()">＋ เพิ่มร้านใหม่</button>
      </template>
    </PageHeader>

    <SkeletonBlock v-if="isLoading && !leadsList.length" variant="cards" :rows="4" />
    <div v-else-if="isError" class="error">{{ error?.message || 'โหลด Pipeline ไม่สำเร็จ' }}</div>

    <div v-else class="kanban">
      <div v-for="lane in LANES" :key="lane.id" class="lane">
        <h4>
          <span>{{ lane.title }}</span>
          <span class="tag" :class="lane.tag">{{ laneLeads(lane.id).length }}</span>
        </h4>

        <div
          v-for="l in laneLeads(lane.id)"
          :key="l.id"
          class="lead"
          style="cursor: pointer"
          @click="openDetailDrawer('lead', l.id)"
        >
          <strong>{{ l.shop_name }}</strong>
          <p>{{ l.shop_type || 'ร้านค้า' }} · {{ l.phone || 'ไม่มีเบอร์' }}</p>
          <div style="display: flex; justify-content: space-between; align-items: center; gap: 6px; flex-wrap: wrap">
            <span class="tag" :class="stageTagClass(l.pipeline_stage)">{{ stageLabel(l.pipeline_stage) }}</span>
            <select
              :value="l.pipeline_stage"
              style="font-size: 13px; padding: 6px 34px 6px 12px; min-height: 36px; border-radius: 12px"
              @click.stop
              @change.stop="moveStage(l, $event.target.value)"
            >
              <option v-for="st in PIPELINE_STAGES" :key="st.id" :value="st.id">{{ st.label }}</option>
            </select>
          </div>
          <div class="lead-actions" @click.stop>
            <button v-if="!isExecutive" type="button" class="btn light lead-action-btn" @click="openLeadQuotation(l)">
              🧾 ใบเสนอราคา
            </button>
            <button
              v-if="!['converted', 'erp_creation_requested', 'erp_match_pending'].includes(l.pipeline_stage)"
              type="button"
              class="btn light lead-action-btn"
              @click="requestErp(l)"
            >
              📨 ขอเปิดรหัส ERP
            </button>
          </div>
        </div>

        <div v-if="!laneLeads(lane.id).length" class="lane-empty">
          <span class="lane-empty-icon" aria-hidden="true">🗂️</span>
          ยังไม่มีร้านในขั้นนี้
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed } from 'vue';
import { useRouter } from 'vue-router';
import { useMutation, useQuery } from '@tanstack/vue-query';
import PageHeader from '../../../shared/components/PageHeader.vue';
import SkeletonBlock from '../../../shared/components/SkeletonBlock.vue';
import { askConfirm, toast } from '../../../shared/composables/useUiStore.js';
import {
  crmGet,
  crmMutate,
  crmQueryClient,
  invalidateCrmData,
  isExecutive,
  openDetailDrawer,
  openQuickAdd,
  PIPELINE_STAGES,
  stageLabel,
  stageTagClass,
} from '../composables/useCrmSession.js';

const router = useRouter();

const LANES = [
  { id: 'new', title: 'ลูกค้าใหม่', tag: 'blue' },
  { id: 'follow', title: 'กำลังติดตาม / เสนอราคา', tag: 'orange' },
  { id: 'visited', title: 'อนุมัติ / เข้าพบแล้ว', tag: 'green' },
  { id: 'erp_pending', title: 'ขอเปิด / จับคู่ ERP', tag: 'purple' },
  { id: 'converted', title: 'ซื้อจริง / เชื่อม ERP', tag: 'gray' },
];

const queryKey = ['crm', 'pipeline-leads'];

const {
  data: leadsData,
  isLoading,
  isError,
  error,
} = useQuery({
  queryKey,
  queryFn: ({ signal }) => crmGet('/leads', { signal }),
});

const leadsList = computed(() => leadsData.value || []);

function openLeadQuotation(lead) {
  const address = [lead.address, lead.district, lead.province].filter(Boolean).join(' ');
  const query = { create: '1' };
  if (lead.converted_erp_customer_id) {
    query.erp_customer_id = String(lead.converted_erp_customer_id);
  } else if (lead.shop_name) {
    query.walk_in_name = lead.shop_name;
  }
  if (lead.phone) query.phone = lead.phone;
  if (address) query.address = address;
  router.push({ name: 'quotations', query });
}

function laneLeads(laneId) {
  if (laneId === 'new')
    return leadsList.value.filter((l) => l.pipeline_stage === 'new_lead' && l.approval_status !== 'approved');
  if (laneId === 'follow')
    return leadsList.value.filter((l) => ['contacted', 'interested', 'quoted', 'follow_up'].includes(l.pipeline_stage));
  if (laneId === 'visited')
    return leadsList.value.filter(
      (l) =>
        l.approval_status === 'approved' &&
        !['converted', 'erp_creation_requested', 'erp_match_pending'].includes(l.pipeline_stage)
    );
  if (laneId === 'erp_pending')
    return leadsList.value.filter((l) => ['erp_creation_requested', 'erp_match_pending'].includes(l.pipeline_stage));
  if (laneId === 'converted') return leadsList.value.filter((l) => l.pipeline_stage === 'converted');
  return [];
}

const stageMutation = useMutation({
  mutationFn: ({ leadId, stage }) => crmMutate(`/leads/${leadId}/stage`, 'PATCH', { pipeline_stage: stage }),
  onMutate: async ({ leadId, stage }) => {
    await crmQueryClient.cancelQueries({ queryKey });
    const previous = crmQueryClient.getQueryData(queryKey);
    crmQueryClient.setQueryData(queryKey, (old) =>
      Array.isArray(old) ? old.map((x) => (x.id === leadId ? { ...x, pipeline_stage: stage } : x)) : old
    );
    return { previous };
  },
  onError: (err, _vars, ctx) => {
    if (ctx?.previous) crmQueryClient.setQueryData(queryKey, ctx.previous);
    toast.error('ย้ายสถานะ Pipeline ไม่สำเร็จ (คืนค่าเดิมแล้ว)', err);
  },
  onSuccess: () => {
    toast.success('อัปเดตสถานะ Pipeline แล้ว');
    invalidateCrmData(['leads', 'master', 'dashboard']);
  },
});

function moveStage(lead, stage) {
  stageMutation.mutate({ leadId: lead.id, stage });
}

async function requestErp(lead) {
  const ok = await askConfirm({
    title: 'ส่งคำขอเปิดรหัสลูกค้า Bplus ERP',
    message: `ส่งร้าน "${lead.shop_name}" เข้าคิวขอเปิดบัญชี ERP โดยไม่สร้างรหัสลงฐาน ERP อัตโนมัติ?`,
    confirmLabel: 'ส่งคำขอ',
  });
  if (!ok) return;
  try {
    await crmMutate(`/customer-master/leads/${lead.id}/request-erp-creation`, 'POST', {
      note: 'ส่งคำขอเปิดบัญชี ERP จากหน้า Lead Pipeline',
    });
    toast.success('ส่งคำขอเปิดบัญชี ERP เรียบร้อย');
    invalidateCrmData(['leads', 'master', 'dashboard']);
  } catch (err) {
    toast.error('ส่งคำขอไม่สำเร็จ', err);
  }
}
</script>

<style scoped>
.lead-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  margin-top: 8px;
}

.lead-action-btn {
  flex: 1 1 115px;
  font-size: 13px;
  padding: 8px 10px;
  min-height: 44px;
}
</style>
