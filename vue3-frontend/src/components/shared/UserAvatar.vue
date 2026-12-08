<template>
  <span :class="['user-avatar', `user-avatar--${size}`]" :style="showImage ? undefined : palette" aria-hidden="true">
    <img
      v-if="showImage"
      :src="avatar!.urls.sm"
      :srcset="srcset"
      :sizes="`${PIXELS[size]}px`"
      :width="PIXELS[size]"
      :height="PIXELS[size]"
      alt=""
      loading="lazy"
      decoding="async"
      @error="failed = src"
    />
    <template v-else>{{ letters }}</template>
  </span>
</template>

<script lang="ts" setup>
import { computed, ref } from 'vue'
import { initials } from '../../helpers/text'
import type { MediaImage } from '../../types/models'

/** Rendered size per prop value, in CSS pixels */
const PIXELS = { sm: 30, md: 38, lg: 48, xl: 96 } as const
/** Widths of the API's avatar variants (config/media.php) */
const VARIANT_WIDTHS: Record<string, number> = { sm: 96, md: 256, lg: 512 }

const props = withDefaults(
  defineProps<{
    user: { id: number; name: string; avatar?: MediaImage | null } | null
    size?: keyof typeof PIXELS
  }>(),
  { size: 'md' }
)

const avatar = computed(() => props.user?.avatar ?? null)
const src = computed(() => avatar.value?.urls.sm ?? null)
// A broken image (deleted, offline) falls back to the initials until the URL changes
const failed = ref<string | null>(null)
const showImage = computed(() => src.value !== null && failed.value !== src.value)

/** The browser picks the smallest variant that is sharp at this size and pixel density */
const srcset = computed(() =>
  Object.entries(avatar.value?.urls ?? {})
    .filter(([variant]) => VARIANT_WIDTHS[variant])
    .map(([variant, url]) => `${url} ${VARIANT_WIDTHS[variant]}w`)
    .join(', ')
)

const letters = computed(() => initials(props.user?.name ?? ''))

// Same hue per member as the chat avatars, so a person looks the same everywhere
const palette = computed(() => {
  if (!props.user) return {}
  const hue = (props.user.id * 137) % 360
  return { '--avatar-bg': `hsl(${hue} 72% 90%)`, '--avatar-fg': `hsl(${hue} 52% 30%)` }
})
</script>

<style scoped>
.user-avatar {
  flex: none;
  display: inline-grid;
  place-items: center;
  overflow: hidden;
  border-radius: 50%;
  background: var(--avatar-bg, var(--surface-elevated));
  color: var(--avatar-fg, var(--muted));
  font-weight: 700;
  letter-spacing: 0.02em;
  user-select: none;
}
.user-avatar img {
  width: 100%;
  height: 100%;
  object-fit: cover;
}
.user-avatar--sm {
  width: 30px;
  height: 30px;
  font-size: 0.68rem;
}
.user-avatar--md {
  width: 38px;
  height: 38px;
  font-size: 0.8rem;
}
.user-avatar--lg {
  width: 48px;
  height: 48px;
  font-size: 0.95rem;
}
.user-avatar--xl {
  width: 96px;
  height: 96px;
  font-size: 1.6rem;
}
</style>
