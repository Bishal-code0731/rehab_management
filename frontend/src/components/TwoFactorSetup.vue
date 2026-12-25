<template>
  <div>
    <div v-if="codes.length">
      <Message severity="success">{{ setup ? 'Two-factor authentication is on.' : 'New recovery codes created. The old ones no longer work.' }}</Message>
      <p class="text-sm text-slate-600 mt-4">Save these one-time recovery codes somewhere safe. Each works once if you lose your phone.</p>
      <div class="grid grid-cols-2 gap-2 mt-3 font-mono text-sm">
        <div v-for="c in codes" :key="c" class="rounded-lg bg-slate-100 px-3 py-2 text-center">{{ c }}</div>
      </div>
      <div class="flex flex-wrap gap-2 mt-4">
        <Button label="I saved them — continue" @click="finish" />
        <Button label="Copy codes" icon="pi pi-copy" severity="secondary" outlined @click="copy" />
      </div>
    </div>
    <div v-else-if="setup" class="grid sm:grid-cols-[220px_1fr] gap-6 items-start">
      <div class="rounded-2xl border border-slate-200 p-2 bg-white" v-html="setup.qr_svg" />
      <div class="space-y-4">
        <ol class="text-sm text-slate-600 space-y-1.5 list-decimal pl-4">
          <li>Open Google Authenticator, Microsoft Authenticator or Authy.</li>
          <li>Scan the QR code (or type the key below).</li>
          <li>Enter the 6-digit code it shows.</li>
        </ol>
        <div class="text-xs text-slate-500">Setup key: <span class="font-mono text-slate-700 break-all">{{ setup.secret }}</span></div>
        <div class="flex flex-wrap items-center gap-3">
          <OtpBoxes v-model="code" :invalid="!!error" :disabled="busy" @complete="confirm" />
          <Button label="Confirm" :loading="busy" :disabled="code.length !== 6" @click="confirm" />
        </div>
        <p v-if="error" class="field-error">{{ error }}</p>
      </div>
    </div>
    <!-- A second step already exists: adding or changing anything needs the password -->
    <form v-else-if="ask" class="max-w-sm space-y-3" @submit.prevent="run">
      <p class="text-sm text-slate-600">{{ ASK_TEXT[ask] }}</p>
      <div><label class="field-label" for="tfa-password">Current password</label>
        <Password v-model="password" inputId="tfa-password" :feedback="false" toggleMask autocomplete="current-password" :invalid="!!error" />
        <p v-if="error" class="field-error">{{ error }}</p></div>
      <div class="flex gap-2"><Button type="submit" label="Continue" :loading="busy" :disabled="!password" />
        <Button type="button" label="Cancel" severity="secondary" text @click="ask = ''; password = ''; error = ''" /></div>
    </form>
    <div v-else-if="s.authenticator_enabled" class="flex flex-wrap items-center gap-2">
      <Tag severity="success" value="Protected" icon="pi pi-check" class="mr-2" />
      <Button label="Move to a new phone" icon="pi pi-mobile" severity="secondary" outlined @click="ask = 'begin'" />
      <Button label="New recovery codes" icon="pi pi-refresh" severity="secondary" outlined @click="ask = 'codes'" />
      <Button v-if="!s.two_factor_required" label="Turn off" icon="pi pi-times" severity="danger" text @click="ask = 'off'" />
    </div>
    <div v-else>
      <Button label="Set up authenticator app" icon="pi pi-qrcode" :loading="busy" @click="s.two_factor_enabled ? (ask = 'begin') : begin()" />
      <p v-if="error" class="field-error mt-2">{{ error }}</p>
    </div>
  </div>
</template>
<script setup>
import { computed, ref } from 'vue'
import { useToast } from 'primevue/usetoast'
import Button from 'primevue/button'
import Password from 'primevue/password'
import Tag from 'primevue/tag'
import OtpBoxes from '@/components/OtpBoxes.vue'
import Message from 'primevue/message'
import http from '@/api/http'
import { useAuth } from '@/stores/auth'
const emit = defineEmits(['done'])
const auth = useAuth(); const toast = useToast()
const s = computed(() => auth.user?.security || {})
const ask = ref(''); const password = ref('')
const ASK_TEXT = {
  begin: 'Enter your password to connect an authenticator app. A phone already connected keeps working until the new one is confirmed.',
  codes: 'Enter your password to create 8 new recovery codes. The old codes stop working.',
  off: 'Enter your password to turn off two-factor authentication.',
}
const setup = ref(null); const code = ref(''); const busy = ref(false); const error = ref(''); const codes = ref([])
// The signed-in profile is refreshed only after the codes were seen: refreshing it hides this box on the profile page.
let user = null
function finish() { if (user) auth.setUser(user); codes.value = []; setup.value = null; code.value = ''; emit('done') }
function copy() { navigator.clipboard?.writeText(codes.value.join('\n')).then(() => toast.add({ severity: 'success', summary: 'Copied', life: 2000 })).catch(() => {}) }
async function guarded(fn) {
  if (busy.value) return
  busy.value = true; error.value = ''
  try { await fn(); ask.value = '' } catch (e) { error.value = Object.values(e.errors || {})[0]?.[0] || e.message } finally { busy.value = false; password.value = '' }
}
const begin = () => guarded(async () => { setup.value = (await http.post('/profile/two-factor', { password: password.value || undefined })).data })
const run = () => {
  if (ask.value === 'begin') return begin()
  if (ask.value === 'codes') return guarded(async () => { const r = await http.post('/profile/two-factor/recovery-codes', { password: password.value }); codes.value = r.data.recovery_codes; user = r.data.user })
  return guarded(async () => { const r = await http.delete('/profile/two-factor', { data: { password: password.value } }); auth.setUser(r.data); toast.add({ severity: 'success', summary: 'Saved', detail: r.message, life: 4000 }) })
}
async function confirm() {
  if (busy.value) return
  busy.value = true; error.value = ''
  try { const r = await http.post('/profile/two-factor/confirm', { code: code.value }); codes.value = r.data.recovery_codes; user = r.data.user }
  catch (e) { error.value = e.message; code.value = '' } finally { busy.value = false }
}
</script>
