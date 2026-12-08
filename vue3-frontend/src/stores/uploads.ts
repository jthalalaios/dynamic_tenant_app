import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import type { UploadLimits } from '../api'

export type ImageCollection = 'avatar' | 'product'

/** Matches the API's config/media.php; replaced by GET /app as soon as it answers */
const FALLBACK_LIMITS: UploadLimits = {
  max_file_kb: 10 * 1024,
  max_request_kb: 12 * 1024,
  mime_types: ['image/jpeg', 'image/png', 'image/webp', 'image/gif'],
  max_megapixels: 25,
  min_dimension: { avatar: 64, product: 200 }
}

/** Why a file was refused before uploading: an i18n key under `uploads.errors` and its params */
export interface ImageProblem {
  key: 'type' | 'size' | 'unreadable' | 'small' | 'pixels'
  params?: Record<string, string | number>
}

/**
 * Image upload limits, and the same checks the API runs, done in the browser first: a refused
 * file never spends the user's bandwidth (or hits nginx's body limit, which a browser cannot
 * read across origins). The API stays the authority; this is only for fast, clear feedback.
 */
export const useUploadStore = defineStore('uploads', () => {
  const limits = ref<UploadLimits>(FALLBACK_LIMITS)

  /** For <input accept>: the picker only offers what the API takes */
  const accept = computed(() => limits.value.mime_types.join(','))
  const maxMegabytes = computed(() => Math.floor(limits.value.max_file_kb / 1024))

  function setLimits(next: UploadLimits | undefined): void {
    if (next && next.max_file_kb > 0 && next.mime_types?.length) limits.value = { ...FALLBACK_LIMITS, ...next }
  }

  function minDimension(collection: ImageCollection): number {
    return limits.value.min_dimension[collection] ?? 1
  }

  async function check(file: File, collection: ImageCollection): Promise<ImageProblem | null> {
    if (!limits.value.mime_types.includes(file.type)) return { key: 'type' }
    if (file.size > limits.value.max_file_kb * 1024) return { key: 'size', params: { max: maxMegabytes.value } }

    const size = await readDimensions(file)
    if (!size) return { key: 'unreadable' }

    const min = minDimension(collection)
    if (Math.min(size.width, size.height) < min) return { key: 'small', params: { min } }
    if (size.width * size.height > limits.value.max_megapixels * 1_000_000) {
      return { key: 'pixels', params: { max: limits.value.max_megapixels } }
    }

    return null
  }

  return { limits, accept, maxMegabytes, setLimits, minDimension, check }
})

/**
 * The image's own size, decoded by the browser (also proves it is an image it can read).
 */
async function readDimensions(file: File): Promise<{ width: number; height: number } | null> {
  if ('createImageBitmap' in window) {
    try {
      const bitmap = await createImageBitmap(file)
      const size = { width: bitmap.width, height: bitmap.height }
      bitmap.close()
      return size
    } catch {
      // Fall through to <img>, which some browsers decode more leniently
    }
  }

  const url = URL.createObjectURL(file)
  try {
    return await new Promise((resolve) => {
      const image = new Image()
      image.onload = () => resolve({ width: image.naturalWidth, height: image.naturalHeight })
      image.onerror = () => resolve(null)
      image.src = url
    })
  } finally {
    URL.revokeObjectURL(url)
  }
}
