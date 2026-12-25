<template>
  <AuthShell>
    <div v-if="!twoFactor">
      <h2 class="text-2xl font-semibold text-slate-900 tracking-tight">Welcome back</h2>
      <p class="text-slate-500 mt-1 text-sm">Sign in with your work email. We'll open your rehab automatically.</p>
      <form class="mt-8 space-y-5" @submit.prevent="submit">
        <div>
          <label class="field-label" for="email">Email</label>
          <IconField><InputIcon class="pi pi-envelope" /><InputText id="email" v-model="form.email" type="email" autocomplete="username" placeholder="you@example.com" :invalid="!!errors.email" autofocus /></IconField>
          <p v-if="errors.email" class="field-error">{{ errors.email[0] }}</p>
        </div>
        <div>
          <div class="flex items-center justify-between"><label class="field-label" for="password">Password</label>
            <router-link to="/forgot-password" class="text-xs text-teal-700 hover:underline mb-1.5">Forgot password?</router-link></div>
          <Password inputId="password" v-model="form.password" :feedback="false" toggleMask autocomplete="current-password" placeholder="••••••••" :invalid="!!errors.password" />
        </div>
        <label class="flex items-center gap-2 text-sm text-slate-600"><Checkbox v-model="form.remember" binary /> Keep me signed in on this device</label>
        <Button type="submit" label="Sign in" icon="pi pi-arrow-right" iconPos="right" class="w-full" :loading="busy" />
      </form>
    </div>
    <div v-else>
      <div class="w-12 h-12 rounded-2xl bg-teal-50 text-teal-700 grid place-items-center mb-4"><i class="pi pi-mobile text-xl" /></div>
      <h2 class="text-2xl font-semibold text-slate-900 tracking-tight">Two-factor check</h2>
      <p class="text-slate-500 mt-1 text-sm">{{ useRecovery ? 'Enter one of your saved recovery codes.' : 'Enter your 6-digit code: from your authenticator app, or your permanent code.' }}</p>
      <form class="mt-8 space-y-5" @submit.prevent="submitCode">
        <OtpBoxes v-if="!useRecovery" v-model="code" :invalid="!!errors.code" :disabled="busy" autofocus @complete="submitCode" />
        <InputText v-else v-model="code" placeholder="XXXXX-XXXXX" class="w-full text-center tracking-widest font-mono" autocomplete="off" autofocus :invalid="!!errors.code" />
        <p v-if="errors.code" class="field-error text-center">{{ errors.code[0] }}</p>
        <Button type="submit" label="Verify and sign in" class="w-full" :loading="busy" :disabled="!useRecovery && code.length !== 6" />
        <button type="button" class="w-full text-sm text-teal-700 hover:underline" @click="useRecovery = !useRecovery; code = ''; errors = {}">{{ useRecovery ? 'Use a 6-digit code instead' : 'Lost your phone? Use a recovery code' }}</button>
        <button type="button" class="w-full text-sm text-slate-500 hover:text-slate-700" @click="startOver()">Use a different account</button>
      </form>
    </div>
  </AuthShell>
</template>

<script setup>
import { reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Button from 'primevue/button'
import InputText from 'primevue/inputtext'
import Password from 'primevue/password'
import Checkbox from 'primevue/checkbox'
import IconField from 'primevue/iconfield'
import InputIcon from 'primevue/inputicon'
import AuthShell from '@/components/AuthShell.vue'
import OtpBoxes from '@/components/OtpBoxes.vue'
import http from '@/api/http'
import { useAuth } from '@/stores/auth'

const auth = useAuth()
const router = useRouter()
const route = useRoute()
const form = reactive({ email: '', password: '', remember: false })
const code = ref('')
const errors = ref({})
const busy = ref(false)
const twoFactor = ref(false)
const useRecovery = ref(false)

function go(user) {
  auth.setUser(user)
  if (auth.needsSecurity) return router.replace({ name: 'secure-account' })
  const next = route.query.next
  router.replace(typeof next === 'string' && next.startsWith('/') ? next : user.type === 'platform' ? '/platform' : '/')
}

async function submit() {
  if (busy.value) return; busy.value = true; errors.value = {}
  try {
    const r = await http.post('/auth/login', form)
    if (r.data.two_factor) { code.value = ''; useRecovery.value = false; twoFactor.value = true }
    else go(r.data.user)
  } catch (e) { errors.value = Object.keys(e.errors).length ? e.errors : { email: [e.message] } } finally { busy.value = false }
}
function startOver(why = '') {
  twoFactor.value = false; useRecovery.value = false; code.value = ''; form.password = ''
  errors.value = why ? { email: [why] } : {}
}
async function submitCode() {
  if (busy.value) return
  busy.value = true; errors.value = {}
  try {
    const r = await http.post('/auth/two-factor', { code: code.value.replace(/\s+/g, '') })
    go(r.data.user)
  } catch (e) {
    errors.value = Object.keys(e.errors).length ? e.errors : { code: [e.message] }
    if (!useRecovery.value) code.value = ''
    // The server ended this sign-in (expired or locked): show why on the first page.
    if (/sign in again/i.test(e.message)) startOver(e.message)
  } finally { busy.value = false }
}
</script>
