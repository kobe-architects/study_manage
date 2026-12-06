// クイズ正解・不正解の効果音
// 鳴らすかどうかは出題設定の「効果音」で切り替える（端末ごとに記憶。既定はオフ。ユーザー指示 2026-12-07）。
// 英単語・スクランブル・学習カード（数学・資格・共テ・鉄緑会）で同じ設定を共有する。
import { ref, watch } from 'vue'
import seikaiUrl from '@/assets/sounds/seikai.mp3'
import fuseikaiUrl from '@/assets/sounds/fuseikai.mp3'

const SE_KEY = 'sm_se_on'

function readSaved(): boolean {
  try {
    return localStorage.getItem(SE_KEY) === '1'
  } catch {
    return false
  }
}

/** 正解・不正解の効果音を鳴らすか（既定はオフ） */
export const seEnabled = ref(readSaved())
watch(seEnabled, (v) => {
  try {
    localStorage.setItem(SE_KEY, v ? '1' : '0')
  } catch {
    // 保存できない環境では今回の画面の間だけ有効
  }
})

const cache: Record<string, HTMLAudioElement> = {}

function play(url: string) {
  try {
    let audio = cache[url]
    if (!audio) {
      audio = new Audio(url)
      cache[url] = audio
    }
    audio.currentTime = 0
    void audio.play().catch(() => {})
  } catch {
    // 再生不可環境では無視
  }
}

/** 正解・不正解の効果音（設定がオフなら鳴らさない） */
export function playResultSound(isCorrect: boolean) {
  if (!seEnabled.value) return
  play(isCorrect ? seikaiUrl : fuseikaiUrl)
}

/** 設定でオンにしたときの試し聞き（正解の音） */
export function previewResultSound() {
  play(seikaiUrl)
}
