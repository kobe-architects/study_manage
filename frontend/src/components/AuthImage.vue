<script setup lang="ts">
import { ref, watch, onBeforeUnmount } from 'vue'
import client from '@/api/client'
import { openImageViewer } from '@/lib/imageViewer'

/**
 * 認証（Bearer トークン）が必要な API 経由の画像を表示するコンポーネント。
 * ネイティブの <img src> ではトークンが付与されず 401 になるため、
 * axios クライアントで blob として取得し object URL に変換して表示する。
 * zoom を付けると、タップで全画面の拡大表示（ピンチ・ドラッグ。lib/imageViewer.ts）を開く。
 */
const props = defineProps<{ src: string | null; alt?: string; zoom?: boolean }>()

const objectUrl = ref<string | null>(null)

function release() {
  if (objectUrl.value) {
    URL.revokeObjectURL(objectUrl.value)
    objectUrl.value = null
  }
}

async function load(src: string | null) {
  release()
  if (!src) return
  // baseURL('/api') と重複しないよう先頭の絶対 URL/`/api` を除去（クエリは保持）
  const path = src.replace(/^.*\/api/, '')
  try {
    const res = await client.get(path, { responseType: 'blob' })
    objectUrl.value = URL.createObjectURL(res.data)
  } catch {
    objectUrl.value = null
  }
}

function onClick(e: MouseEvent) {
  if (!props.zoom || !props.src) return
  e.stopPropagation()
  openImageViewer(props.src, props.alt ?? '')
}

watch(() => props.src, (s) => load(s), { immediate: true })
onBeforeUnmount(release)
</script>

<template>
  <img v-if="objectUrl" :src="objectUrl" :alt="alt ?? ''" :class="{ 'ai-zoom': zoom }" @click="onClick" />
</template>

<style scoped>
.ai-zoom {
  cursor: zoom-in;
}
</style>
