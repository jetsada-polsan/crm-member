<template>
  <main class="line-handoff">
    <section class="card">
      <p class="brand">POPSTAR Connect</p>
      <h1>เช็กแต้มผ่าน LINE</h1>
      <p>เพิ่มเพื่อน POPSTAR LINE OA แล้วส่งเบอร์ร้านในแชท ทีมงานจะตรวจสอบและยืนยันบัญชีให้คุณ</p>
      <a v-if="addFriendUrl" :href="addFriendUrl" class="btn primary">เพิ่มเพื่อน POPSTAR LINE OA</a>
      <p v-else-if="ready" class="muted">ขอลิงก์ LINE OA จากทีมงาน POPSTAR ได้โดยตรง</p>
      <p class="muted">เมื่อยืนยันแล้ว กด <strong>เช็กแต้ม</strong> ใน LINE ได้เลย โดยไม่ต้องล็อกอินเว็บไซต์</p>
    </section>
  </main>
</template>

<script setup>
import { onMounted, ref } from 'vue';
import { apiGet } from '../../shared/api/http.js';

const addFriendUrl = ref('');
const ready = ref(false);

onMounted(async () => {
  try {
    const data = await apiGet('/api/member/line-oa');
    addFriendUrl.value = data?.add_friend_url || '';
  } catch {
    // The contact instructions remain available when the API cannot be reached.
  } finally {
    ready.value = true;
  }
});
</script>

<style scoped>
.line-handoff {
  min-height: 100svh;
  display: grid;
  place-items: center;
  padding: 20px;
  background: linear-gradient(145deg, #ecfdf5, #eff6ff);
}
.card {
  width: min(100%, 520px);
  padding: clamp(24px, 6vw, 46px);
  line-height: 1.7;
  background: #fff;
}
.brand { color: #087056; font-weight: 800; }
h1 { font-size: clamp(24px, 5vw, 34px); line-height: 1.32; }
.btn { margin-block: 10px; }
</style>
