<script setup lang="ts">
import HelpTip from '@/components/HelpTip.vue'
import { previewResultSound, seEnabled } from '@/lib/sound'

/**
 * 出題設定の「効果音」切り替え（英単語・スクランブル・学習カードで共通）。
 * 正解・不正解の効果音を鳴らすか。端末ごとに記憶し、既定はオフ。オンにしたときは正解の音を試しに鳴らす。
 */
function toggle() {
  seEnabled.value = !seEnabled.value
  if (seEnabled.value) previewResultSound()
}
</script>

<template>
  <div class="se-row">
    <div class="se-lab">
      効果音
      <HelpTip text="解答したときに正解・不正解の効果音を鳴らします。&#10;設定は端末ごとに記憶し、英単語・スクランブル・数学学習などの出題で共通です。" />
    </div>
    <button class="se-toggle" :class="{ on: seEnabled }" role="switch" :aria-checked="seEnabled" aria-label="正解・不正解の効果音" @click="toggle">
      <span></span>
    </button>
  </div>
</template>

<style scoped>
.se-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  margin: 0 0 14px;
}
.se-lab {
  display: flex;
  align-items: center;
  gap: 6px;
  font-size: 12px;
  font-weight: 500;
  color: var(--mut);
}
.se-toggle {
  flex-shrink: 0;
  width: 42px;
  height: 24px;
  border-radius: 99px;
  border: none;
  cursor: pointer;
  background: #d3d7dd;
  position: relative;
  transition: background 0.15s;
}
.se-toggle.on {
  background: #1c2024;
}
.se-toggle span {
  position: absolute;
  top: 2px;
  left: 2px;
  width: 20px;
  height: 20px;
  border-radius: 50%;
  background: #fff;
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.2);
  transition: left 0.15s;
}
.se-toggle.on span {
  left: 20px;
}
</style>
