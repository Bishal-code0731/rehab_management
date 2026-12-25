<template>
  <div class="space-y-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
      <div><h1 class="page-title">Rehabs</h1><p class="page-sub">Create rehabs and give each one its first administrator.</p></div>
      <Button label="Add rehab" icon="pi pi-plus" @click="openCreate" />
    </div>
    <div class="card">
      <div class="p-4 flex flex-wrap gap-3 border-b border-slate-100">
        <IconField class="flex-1 min-w-[220px]"><InputIcon class="pi pi-search" /><InputText v-model="q" placeholder="Search name, code or email" @input="debounced" /></IconField>
        <SelectButton v-model="status" :options="statusOptions" optionLabel="l" optionValue="v" @change="load(1)" />
      </div>
      <DataTable :value="rows" :loading="loading" lazy paginator :first="((meta.current_page || 1) - 1) * (meta.per_page || 15)" :rows="meta.per_page || 15" :totalRecords="meta.total || 0" @page="(e) => load(e.page + 1)" rowHover @row-click="(e) => $router.push(`/platform/rehabs/${e.data.id}`)" class="cursor-pointer">
        <template #empty><EmptyState icon="pi-building" title="No rehabs found" /></template>
        <Column header="Rehab"><template #body="{ data }">
          <div class="flex items-center gap-3"><div class="w-9 h-9 rounded-xl bg-teal-50 text-teal-700 grid place-items-center font-semibold text-xs">{{ data.code }}</div>
            <div><div class="font-medium text-slate-800">{{ data.name }}</div><div class="text-xs text-slate-500">{{ data.email || data.phone || '—' }}</div></div></div>
        </template></Column>
        <Column header="Staff" field="staff_count" />
        <Column header="Patients"><template #body="{ data }">{{ data.patients_in_treatment }} <span class="text-slate-400">/ {{ data.patients_total }}</span></template></Column>
        <Column header="Subscription"><template #body="{ data }"><SubscriptionTag :state="data.subscription?.state" />
          <div v-if="data.subscription?.expires_at" class="text-xs text-slate-500 mt-1 whitespace-nowrap">Expires {{ date(data.subscription.expires_at) }}</div></template></Column>
        <Column header="Access"><template #body="{ data }"><Tag v-if="data.status === 'active'" severity="success" value="Active" /><Tag v-else-if="data.suspension_type === 'payment'" severity="warn" value="On hold" /><Tag v-else severity="danger" value="Suspended" /></template></Column>
        <Column header="Created"><template #body="{ data }">{{ date(data.created_at) }}</template></Column>
      </DataTable>
    </div>

    <Dialog v-model:visible="showCreate" modal header="Add a new rehab" :style="{ width: '760px' }" :breakpoints="{ '800px': '95vw' }">
      <form class="space-y-6" @submit.prevent="create">
        <div>
          <div class="section-title mb-3"><i class="pi pi-building text-teal-600" /> Rehab details</div>
          <div class="grid sm:grid-cols-2 gap-4">
            <Field label="Rehab name *" :error="errors.name"><InputText v-model="form.name" placeholder="Attariya Rehabilitation Centre" /></Field>
            <Field label="Name in Nepali" :error="errors.name_ne"><InputText v-model="form.name_ne" placeholder="अत्तरिया पुनर्स्थापना केन्द्र" /></Field>
            <Field label="Rehab code * (2–6 letters, used in every ID)" :error="errors.code"><InputText v-model="form.code" placeholder="ATR" maxlength="6" class="uppercase" /></Field>
            <Field label="PAN / VAT number" :error="errors.pan_vat_number"><InputText v-model="form.pan_vat_number" /></Field>
            <Field label="Email" :error="errors.email"><InputText v-model="form.email" type="email" /></Field>
            <Field label="Phone" :error="errors.phone"><InputText v-model="form.phone" /></Field>
            <Field label="Address" :error="errors.address" class="sm:col-span-2"><InputText v-model="form.address" /></Field>
          </div>
        </div>
        <div>
          <div class="section-title mb-3"><i class="pi pi-user text-teal-600" /> First Rehab Admin</div>
          <div class="grid sm:grid-cols-2 gap-4">
            <Field label="Full name *" :error="errors.admin_name"><InputText v-model="form.admin_name" /></Field>
            <Field label="Email (login) *" :error="errors.admin_email"><InputText v-model="form.admin_email" type="email" /></Field>
            <Field label="Phone" :error="errors.admin_phone"><InputText v-model="form.admin_phone" /></Field>
            <div />
            <Field label="Temporary password *" :error="errors.admin_password"><Password v-model="form.admin_password" toggleMask /></Field>
            <Field label="Confirm password *"><Password v-model="form.admin_password_confirmation" :feedback="false" toggleMask /></Field>
          </div>
          <p class="text-xs text-slate-500 mt-2">They must change this password and set up two-factor authentication at first sign-in.</p>
        </div>
        <div class="flex justify-end gap-2"><Button label="Cancel" severity="secondary" text @click="showCreate = false" /><Button type="submit" label="Create rehab" icon="pi pi-check" :loading="busy" /></div>
      </form>
    </Dialog>
  </div>
</template>
<script setup>
import { onMounted, reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Button from 'primevue/button'
import DataTable from 'primevue/datatable'
import Column from 'primevue/column'
import Tag from 'primevue/tag'
import Dialog from 'primevue/dialog'
import InputText from 'primevue/inputtext'
import Password from 'primevue/password'
import SelectButton from 'primevue/selectbutton'
import IconField from 'primevue/iconfield'
import InputIcon from 'primevue/inputicon'
import { useToast } from 'primevue/usetoast'
import EmptyState from '@/components/EmptyState.vue'
import SubscriptionTag from '@/components/platform/SubscriptionTag.vue'
import Field from '@/components/Field.vue'
import { openedFromHistory, usePageMemory } from '@/utils/nav'
import http from '@/api/http'
import { date, label } from '@/utils/format'

const route = useRoute(); const router = useRouter(); const toast = useToast()
const rows = ref([]); const meta = ref({}); const loading = ref(false); const q = ref(''); const status = ref('')
const statusOptions = [{ l: 'All', v: '' }, { l: 'Active', v: 'active' }, { l: 'On hold / suspended', v: 'suspended' }]
const showCreate = ref(false); const busy = ref(false); const errors = ref({})
const blank = () => ({ name: '', name_ne: '', code: '', email: '', phone: '', address: '', pan_vat_number: '', admin_name: '', admin_email: '', admin_phone: '', admin_password: '', admin_password_confirmation: '' })
const form = reactive(blank())

const saved = usePageMemory('rehabs', () => ({ q: q.value, status: status.value, page: meta.value?.current_page }), (s) => { q.value = s.q; status.value = s.status })
let seq = 0 // only the newest answer is shown when searches overlap
async function load(page = 1) {
  loading.value = true; const my = ++seq
  try { const r = await http.get('/platform/rehabs', { params: { page, q: q.value, status: status.value } }); if (my !== seq) return; rows.value = r.data; meta.value = r.meta } finally { if (my === seq) loading.value = false }
}
let t; function debounced() { clearTimeout(t); t = setTimeout(() => load(1), 300) }
function openCreate() { Object.assign(form, blank()); errors.value = {}; showCreate.value = true }
async function create() {
  if (busy.value) return; busy.value = true; errors.value = {}
  try {
    const r = await http.post('/platform/rehabs', { ...form, code: form.code.toUpperCase() })
    showCreate.value = false
    toast.add({ severity: 'success', summary: 'Rehab created', detail: r.message, life: 6000 })
    router.push(`/platform/rehabs/${r.data.rehab.id}`)
  } catch (e) { errors.value = e.errors; if (!Object.keys(e.errors).length) toast.add({ severity: 'error', summary: 'Not created', detail: e.message }) } finally { busy.value = false }
}
onMounted(() => { load(saved.page || 1); if (route.query.new && !openedFromHistory()) openCreate() })
</script>
