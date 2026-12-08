<template>
  <div class="image-uploader" :class="{ 'image-uploader--dragging': dragging }">
    <div
      :class="['image-uploader__preview', `image-uploader__preview--${shape}`]"
      @dragover.prevent="dragging = !busy && !disabled"
      @dragleave="dragging = false"
      @drop.prevent="onDrop"
    >
      <img v-if="previewUrl" :src="previewUrl" alt="" decoding="async" />
      <i v-else :class="['pi', collection === 'avatar' ? 'pi-user' : 'pi-image']" aria-hidden="true"></i>
      <div v-if="uploading" class="image-uploader__progress">
        <ProgressBar :value="progress" :showValue="false" />
      </div>
    </div>

    <div class="image-uploader__body">
      <div class="image-uploader__actions">
        <Button
          type="button"
          :label="hasImage ? t('uploads.change') : t('uploads.choose')"
          icon="pi pi-upload"
          size="small"
          severity="secondary"
          outlined
          :disabled="busy || disabled"
          :aria-describedby="hintId"
          @click="input?.click()"
        />
        <Button
          v-if="hasImage && (pending || remove)"
          type="button"
          :label="t('uploads.remove')"
          icon="pi pi-trash"
          size="small"
          severity="danger"
          text
          :loading="removing"
          :disabled="busy || disabled"
          @click="onRemove"
        />
      </div>
      <small :id="hintId" class="muted">
        {{ t('uploads.hint', { max: uploads.maxMegabytes, min: uploads.minDimension(collection) }) }}
      </small>
      <small v-if="uploading" class="muted" aria-live="polite">{{ t('uploads.uploading', { percent: progress }) }}</small>
      <small v-if="error" class="field-error" role="alert">{{ error }}</small>
    </div>

    <input ref="input" type="file" class="image-uploader__input" :accept="uploads.accept" tabindex="-1" aria-hidden="true" @change="onPick" />
  </div>
</template>

<script lang="ts" setup>
import { computed, onBeforeUnmount, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import ProgressBar from 'primevue/progressbar'
import { ApiError, type UploadOptions } from '../../api'
import { useUploadStore, type ImageCollection } from '../../stores'
import type { MediaImage } from '../../types/models'

const props = withDefaults(
  defineProps<{
    /** The stored image */
    current: MediaImage | null
    collection: ImageCollection
    /** Variant shown as the preview (avatar: md, product: card) */
    previewVariant?: string
    /**
     * Immediate mode: called with the chosen file, resolves once stored (the parent then passes
     * the new `current`). Without it the file is only held in `pending` (deferred mode), for
     * records that do not exist yet: the parent uploads it after creating them.
     */
    upload?: (file: File, options: UploadOptions) => Promise<unknown>
    /** Removes the stored image (immediate mode) */
    remove?: () => Promise<unknown>
    disabled?: boolean
  }>(),
  { previewVariant: undefined, upload: undefined, remove: undefined, disabled: false }
)

/** Deferred mode: the file chosen but not uploaded yet */
const pending = defineModel<File | null>('pending', { default: null })

const { t } = useI18n()
const uploads = useUploadStore()
const hintId = useId()

const input = ref<HTMLInputElement | null>(null)
const localUrl = ref<string | null>(null)
const uploading = ref(false)
const removing = ref(false)
const progress = ref(0)
const error = ref<string | null>(null)
const dragging = ref(false)
let controller: AbortController | null = null

const shape = computed(() => (props.collection === 'avatar' ? 'circle' : 'rect'))
const busy = computed(() => uploading.value || removing.value)
const storedUrl = computed(() => {
  const urls = props.current?.urls ?? {}
  return (props.previewVariant && urls[props.previewVariant]) || Object.values(urls)[0] || null
})
const previewUrl = computed(() => localUrl.value ?? storedUrl.value)
const hasImage = computed(() => previewUrl.value !== null)

function setLocalPreview(file: File | null): void {
  if (localUrl.value) URL.revokeObjectURL(localUrl.value)
  localUrl.value = file ? URL.createObjectURL(file) : null
}

// The parent cleared the pending file (dialog reset): drop its preview too
watch(pending, (file) => {
  if (!file && !uploading.value) setLocalPreview(null)
})

async function accept(file: File): Promise<void> {
  error.value = null
  const problem = await uploads.check(file, props.collection)
  if (problem) {
    error.value = t(`uploads.errors.${problem.key}`, problem.params ?? {})
    return
  }

  setLocalPreview(file)

  if (!props.upload) {
    pending.value = file
    return
  }

  uploading.value = true
  progress.value = 0
  controller = new AbortController()
  try {
    await props.upload(file, { onProgress: (p) => (progress.value = p), signal: controller.signal })
    // The stored image (new `current`) replaces the local preview
    setLocalPreview(null)
  } catch (err) {
    if (controller?.signal.aborted) return
    setLocalPreview(null)
    error.value = describe(err)
  } finally {
    uploading.value = false
    controller = null
  }
}

function describe(err: unknown): string {
  const apiError = ApiError.from(err)
  if (apiError.status === 422) return apiError.firstError('image') ?? apiError.message
  if (apiError.status === 413) return t('uploads.errors.size', { max: uploads.maxMegabytes })
  if (apiError.status === 429) return t('uploads.errors.tooMany')
  if (apiError.status === 403) return t('uploads.errors.forbidden')
  return t('uploads.errors.failed')
}

function onPick(event: Event): void {
  const target = event.target as HTMLInputElement
  const file = target.files?.[0]
  // Reset, so choosing the same file again still fires `change`
  target.value = ''
  if (file) void accept(file)
}

function onDrop(event: DragEvent): void {
  dragging.value = false
  if (busy.value || props.disabled) return
  const file = event.dataTransfer?.files?.[0]
  if (file) void accept(file)
}

async function onRemove(): Promise<void> {
  error.value = null
  if (pending.value) {
    pending.value = null
    setLocalPreview(null)
    return
  }
  if (!props.remove) return

  removing.value = true
  try {
    await props.remove()
  } catch (err) {
    error.value = describe(err)
  } finally {
    removing.value = false
  }
}

onBeforeUnmount(() => {
  controller?.abort()
  setLocalPreview(null)
})
</script>

<style scoped>
.image-uploader {
  display: flex;
  align-items: center;
  gap: 1rem;
}
.image-uploader__preview {
  position: relative;
  flex: none;
  display: grid;
  place-items: center;
  overflow: hidden;
  color: var(--muted);
  background: var(--surface-elevated);
  border: 1px dashed var(--border);
  transition: border-color 0.15s ease, box-shadow 0.15s ease;
}
.image-uploader--dragging .image-uploader__preview {
  border-color: var(--primary);
  box-shadow: 0 0 0 3px color-mix(in srgb, var(--primary) 25%, transparent);
}
.image-uploader__preview--circle {
  width: 96px;
  height: 96px;
  border-radius: 50%;
}
.image-uploader__preview--rect {
  width: 160px;
  height: 120px;
  border-radius: 12px;
}
.image-uploader__preview img {
  width: 100%;
  height: 100%;
  object-fit: cover;
}
.image-uploader__preview > .pi {
  font-size: 1.8rem;
}
.image-uploader__progress {
  position: absolute;
  inset: auto 0.5rem 0.5rem;
}
.image-uploader__progress :deep(.p-progressbar) {
  height: 6px;
}
.image-uploader__body {
  display: grid;
  gap: 0.35rem;
  min-width: 0;
}
.image-uploader__actions {
  display: flex;
  flex-wrap: wrap;
  gap: 0.4rem;
}
.image-uploader__input {
  display: none;
}
</style>
