<template>
  <form class="space-y-3" @submit.prevent="save">
    <p class="text-sm text-slate-600">
      <Tag v-if="auth.user?.security.fixed_code_set" severity="success" value="Permanent code set" icon="pi pi-check" class="mr-2" />
      Choose your own 6-digit code to type whenever sign-in asks for a code. You can change it anytime here.
    </p>
    <div class="grid sm:grid-cols-3 gap-3">
      <Field label="New 6-digit code" :error="errors.code"><InputText v-model="f.code" maxlength="6" inputmode="numeric" autocomplete="off" aria-label="New 6-digit code" /></Field>
      <Field label="Repeat code"><InputText v-model="f.code_confirmation" maxlength="6" inputmode="numeric" autocomplete="off" aria-label="Repeat code" /></Field>
      <Field label="Current password" :error="errors.password"><InputText v-model="f.password" type="password" autocomplete="current-password" aria-label="Current password" /></Field>
    </div>
    <div class="flex justify-end"><Button type="submit" :label="auth.user?.security.fixed_code_set ? 'Change code' : 'Save code'" icon="pi pi-key" :loading="busy" /></div>
  </form>
</template>
<script setup>
import { reactive, ref } from 'vue'
import Button from 'primevue/button'
import InputText from 'primevue/inputtext'
import Tag from 'primevue/tag'
import { useToast } from 'primevue/usetoast'
import Field from '@/components/Field.vue'
import http from '@/api/http'
import { useAuth } from '@/stores/auth'
const emit = defineEmits(['done'])
const auth = useAuth(); const toast = useToast()
const f = reactive({ code: '', code_confirmation: '', password: '' }); const errors = ref({}); const busy = ref(false)
async function save() {
  if (busy.value) return; busy.value = true; errors.value = {}
  try {
    const r = await http.put('/profile/two-factor/fixed-code', f)
    toast.add({ severity: 'success', summary: 'Saved', detail: r.message, life: 5000 })
    Object.assign(f, { code: '', code_confirmation: '', password: '' })
    await auth.fetch()
    emit('done')
  } catch (e) {
    errors.value = Object.fromEntries(Object.entries(e.errors || {}).map(([k, v]) => [k, v[0]]))
    if (!Object.keys(errors.value).length) toast.add({ severity: 'error', summary: e.message, life: 5000 })
  } finally { busy.value = false }
}
</script>
