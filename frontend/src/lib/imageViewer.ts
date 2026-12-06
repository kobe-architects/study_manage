// 画像の拡大表示（表示は components/ImageViewerHost.vue。App.vue に 1 つだけ置く）。
// 学習カードの原本の切り抜き・リード文・解説／図解の画像をタップすると全画面で開き、ピンチ・ホイールで拡大縮小、ドラッグで移動できる。
import { reactive } from 'vue'

export const imageViewerState = reactive<{
  open: boolean
  /** 表示のたびに増える（ビューアが読み込み直す合図） */
  seq: number
  /** 認証つき API の画像のパス（AuthImage と同じ。/cards/items/1/image/problem?v=… など） */
  src: string
  alt: string
}>({ open: false, seq: 0, src: '', alt: '' })

export function openImageViewer(src: string, alt = '') {
  Object.assign(imageViewerState, { open: true, seq: imageViewerState.seq + 1, src, alt })
}

export function closeImageViewer() {
  imageViewerState.open = false
}
