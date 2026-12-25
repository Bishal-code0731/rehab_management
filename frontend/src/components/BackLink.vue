<template>
  <a :href="router.resolve(to).href" @click="go"><slot /></a>
</template>
<script setup>
// A "Back" link. It steps back in history when the user came from that page, so filters and scroll position
// return and Back/Forward never loop. Opened directly (bookmark, new tab), it opens the parent page.
import { useRouter } from 'vue-router'
import { goBack } from '@/utils/nav'
const props = defineProps({ to: { type: String, required: true }, any: Boolean })
const router = useRouter()
function go(e) {
  if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button) return
  e.preventDefault()
  goBack(router, props.to, { any: props.any })
}
</script>
