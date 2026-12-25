<template>
  <div class="space-y-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
      <div>
        <h1 class="page-title">Patient Financial Management</h1>
        <p class="page-sub">Search a patient, record treatment charges and installment payments, and review the payment statement.</p>
      </div>
      <BackLink v-if="patientId" to="/accounts"><Button label="Back to search" icon="pi pi-arrow-left" text severity="secondary" tabindex="-1" /></BackLink>
    </div>

    <!-- Search -->
    <div class="card overflow-hidden">
      <div class="px-6 py-4 border-b border-slate-100 flex flex-wrap items-center justify-between gap-3">
        <div class="section-title"><i class="pi pi-search text-teal-600" /> Search Patients</div>
        <Button v-if="patientId" :label="searchOpen ? 'Hide results' : 'Show results'" :icon="searchOpen ? 'pi pi-chevron-up' : 'pi pi-chevron-down'" text size="small" severity="secondary" @click="searchOpen = !searchOpen" />
      </div>
      <form class="p-4 flex flex-wrap gap-3 border-b border-slate-100" role="search" @submit.prevent="search">
        <label for="acc-search" class="sr-only">Search patients</label>
        <IconField class="flex-1 min-w-[240px]">
          <InputIcon class="pi pi-search" />
          <InputText id="acc-search" v-model="q" placeholder="Patient name, mobile, email, or Patient User Code" autocomplete="off" @input="debounced" />
        </IconField>
        <Button type="submit" label="Search" icon="pi pi-search" :loading="searching" />
      </form>
      <div v-show="searchOpen || !patientId">
        <div v-if="!q.trim() && !searching" class="px-6 pt-3 text-xs text-slate-400">Showing the 15 most recently registered patients.</div>
        <DataTable :value="results" :loading="searching" rowHover scrollable :scrollHeight="patientId ? '320px' : undefined" :rowClass="(r) => (String(r.id) === String(patientId) ? '!bg-teal-50/70' : '')">
          <template #empty><EmptyState icon="pi-users" title="No patients found" text="Try a different name, mobile number, email or user code." /></template>
          <Column header="Patient User Code"><template #body="{ data }"><span class="font-mono text-xs text-slate-600">{{ data.patient_code }}</span></template></Column>
          <Column header="Patient"><template #body="{ data }">
            <div class="flex items-center gap-3"><Avatar :photo="data.photo_url" :name="data.full_name" /><span class="font-medium text-slate-800">{{ data.full_name }}</span></div>
          </template></Column>
          <Column header="Mobile"><template #body="{ data }"><span class="text-sm">{{ data.phone || '—' }}</span></template></Column>
          <Column header="Email"><template #body="{ data }"><span class="text-sm break-all">{{ data.email || '—' }}</span></template></Column>
          <Column header="Status"><template #body="{ data }"><Tag :value="label(data.status)" :severity="data.status === 'in_treatment' ? 'success' : 'secondary'" /></template></Column>
          <Column header="Balance"><template #body="{ data }"><span :class="['font-medium whitespace-nowrap', data.balance > 0 ? 'text-rose-600' : 'text-emerald-700']">{{ npr(data.balance) }}</span></template></Column>
          <Column header=""><template #body="{ data }">
            <Button :label="String(data.id) === String(patientId) ? 'Selected' : 'Select'" size="small" :outlined="String(data.id) !== String(patientId)" :aria-label="`Select ${data.full_name}`" @click="select(data.id)" />
          </template></Column>
        </DataTable>
      </div>
    </div>

    <!-- Selected patient -->
    <template v-if="patientId">
      <div v-if="loadingLedger && !ledger" class="space-y-4"><Skeleton height="96px" borderRadius="16px" /><div class="grid sm:grid-cols-3 gap-4"><Skeleton v-for="i in 3" :key="i" height="96px" borderRadius="16px" /></div><Skeleton height="260px" borderRadius="16px" /></div>
      <div v-else-if="ledgerError" class="card"><EmptyState icon="pi-exclamation-triangle" title="Could not load this account" :text="ledgerError"><Button label="Retry" size="small" @click="loadLedger" /></EmptyState></div>
      <template v-else-if="ledger">
        <!-- Header -->
        <div class="card card-pad flex flex-wrap items-center gap-4">
          <Avatar :photo="p.photo_url" :name="p.full_name" size="lg" />
          <div class="flex-1 min-w-[200px]">
            <div class="flex flex-wrap items-center gap-2"><h2 class="text-lg font-semibold text-slate-900">{{ p.full_name }}</h2><Tag :value="label(p.status)" :severity="p.status === 'in_treatment' ? 'success' : 'secondary'" /><Tag v-if="p.category" :value="label(p.category)" severity="info" /></div>
            <div class="text-sm text-slate-500 mt-0.5 flex flex-wrap gap-x-4 gap-y-1">
              <span><i class="pi pi-id-card text-xs mr-1" />{{ p.patient_code }}</span>
              <span v-if="p.phone"><i class="pi pi-phone text-xs mr-1" />{{ p.phone }}</span>
              <span v-if="p.email"><i class="pi pi-envelope text-xs mr-1" />{{ p.email }}</span>
              <span v-if="p.monthly_fee !== null && p.monthly_fee !== undefined"><i class="pi pi-calendar text-xs mr-1" />Monthly fee {{ npr(p.monthly_fee) }}</span>
            </div>
          </div>
          <router-link v-if="auth.can('patients.view')" :to="`/patients/${p.id}`"><Button label="Open patient profile" icon="pi pi-external-link" outlined size="small" /></router-link>
        </div>

        <div class="grid sm:grid-cols-3 gap-4">
          <StatCard label="Total charged" :value="npr(t.charged)" icon="pi-file" tone="slate" />
          <StatCard label="Total paid" :value="npr(t.paid)" icon="pi-wallet" tone="emerald" />
          <StatCard label="Balance due" :value="npr(t.balance)" icon="pi-exclamation-circle" :tone="t.balance > 0 ? 'rose' : 'teal'" :hint="t.balance > 0 ? 'Outstanding' : 'Fully settled'" />
        </div>

        <!-- Forms -->
        <div v-if="canManage" class="grid lg:grid-cols-2 gap-6">
          <form class="card card-pad space-y-4" novalidate @submit.prevent="saveCharge">
            <div class="section-title"><i class="pi pi-plus-circle text-teal-600" /> Record Treatment Charge</div>
            <Field label="Charge Category" :error="chargeErr.category">
              <Select v-model="charge.category" inputId="charge_category" :options="categoryOptions" optionLabel="label" optionValue="value" placeholder="Select category" :invalid="!!chargeErr.category" @change="onCategory" />
            </Field>
            <Field :label="isMonthly ? 'Billing Month *' : 'Billing Month (required for Monthly Fee)'" :error="chargeErr.billing_month || monthTaken" :hint="isMonthly ? 'Each month can be charged only once.' : ''">
              <DatePicker v-model="charge.month" inputId="billing_month" view="month" dateFormat="MM yy" showIcon :disabled="!isMonthly" :invalid="!!(chargeErr.billing_month || monthTaken)" placeholder="Select month" @update:modelValue="onMonth" />
            </Field>
            <Field label="Description" :error="chargeErr.description">
              <InputText id="charge_description" v-model="charge.description" maxlength="255" :invalid="!!chargeErr.description" @input="charge.descTouched = true" />
            </Field>
            <Field label="Amount (NPR)" :error="chargeErr.amount">
              <InputNumber v-model="charge.amount" inputId="charge_amount" mode="decimal" :minFractionDigits="0" :maxFractionDigits="2" :min="0" locale="en-IN" prefix="Rs " :invalid="!!chargeErr.amount" />
            </Field>
            <div class="flex justify-end"><Button type="submit" label="Record charge" icon="pi pi-check" :loading="savingCharge" :disabled="!!monthTaken" /></div>
          </form>

          <form class="card card-pad space-y-4" novalidate @submit.prevent="savePayment">
            <div class="flex items-center justify-between gap-2">
              <div class="section-title"><i class="pi pi-wallet text-teal-600" /> Record Installment Payment</div>
              <span class="chip" :class="t.balance > 0 ? 'bg-rose-50 text-rose-700' : 'bg-emerald-50 text-emerald-700'">Balance {{ npr(t.balance) }}</span>
            </div>
            <Field label="Payment Amount (NPR)" :error="payErr.amount" :hint="t.balance > 0 ? `Up to ${npr(t.balance)}` : 'No balance due. Record a charge first.'">
              <InputNumber v-model="pay.amount" inputId="payment_amount" mode="decimal" :minFractionDigits="0" :maxFractionDigits="2" :min="0" locale="en-IN" prefix="Rs " :invalid="!!payErr.amount" />
            </Field>
            <div v-if="t.balance > 0" class="-mt-2"><button type="button" class="text-xs text-teal-700 hover:underline" @click="pay.amount = t.balance">Pay full balance</button></div>
            <Field label="Payment Method" :error="payErr.method">
              <Select v-model="pay.method" inputId="payment_method" :options="ledger.methods || []" placeholder="Select method" :invalid="!!payErr.method" />
            </Field>
            <Field label="Reference (optional)" :error="payErr.reference">
              <InputText id="reference_number" v-model="pay.reference" maxlength="120" placeholder="Receipt, cheque or transaction number" />
            </Field>
            <Field label="Notes (optional)" :error="payErr.notes">
              <Textarea id="payment_notes" v-model="pay.notes" rows="2" maxlength="255" autoResize />
            </Field>
            <div class="flex justify-end"><Button type="submit" label="Record payment" icon="pi pi-check" :loading="savingPayment" :disabled="t.balance <= 0" /></div>
          </form>
        </div>

        <!-- Statement -->
        <div class="card overflow-hidden">
          <div class="px-6 py-4 border-b border-slate-100 flex flex-wrap items-center justify-between gap-2">
            <div class="section-title"><i class="pi pi-list text-teal-600" /> Patient Payment Statement</div>
            <span class="text-xs text-slate-400 flex items-center gap-1"><i class="pi pi-lock text-[11px]" /> Entries are permanent and cannot be edited or voided.</span>
          </div>
          <DataTable :value="ledger.transactions || []" :loading="loadingLedger" rowHover paginator :rows="20" :alwaysShowPaginator="false">
            <template #empty><EmptyState icon="pi-receipt" title="No transactions yet" text="Charges and payments for this patient will appear here." /></template>
            <Column header="Date & Time"><template #body="{ data }"><span class="text-sm whitespace-nowrap">{{ dateTime(data.at) }}</span></template></Column>
            <Column header="Transaction"><template #body="{ data }">
              <div class="flex items-center gap-2">
                <Tag :value="data.type === 'charge' ? 'Charge' : 'Payment'" :severity="data.type === 'charge' ? 'warn' : 'success'" />
                <div><div class="text-sm font-medium text-slate-800">{{ data.label }}</div><div v-if="data.period" class="text-xs text-slate-500">{{ monthLabel(data.period) }}</div></div>
              </div>
            </template></Column>
            <Column header="Description"><template #body="{ data }"><span class="text-sm text-slate-600">{{ data.description || '—' }}</span></template></Column>
            <Column header="Charge" class="text-right"><template #body="{ data }"><span class="text-sm whitespace-nowrap">{{ data.charge ? npr(data.charge) : '—' }}</span></template></Column>
            <Column header="Payment" class="text-right"><template #body="{ data }"><span class="text-sm whitespace-nowrap text-emerald-700">{{ data.payment ? npr(data.payment) : '—' }}</span></template></Column>
            <Column header="Balance After Entry" class="text-right"><template #body="{ data }"><span :class="['text-sm font-medium whitespace-nowrap', data.balance > 0 ? 'text-rose-600' : 'text-slate-700']">{{ npr(data.balance) }}</span></template></Column>
            <Column header="By"><template #body="{ data }"><span class="text-sm">{{ data.by || '—' }}</span></template></Column>
          </DataTable>
        </div>
      </template>
    </template>
    <div v-else-if="!searching && results.length" class="text-center text-sm text-slate-400">Select a patient to view their account.</div>
  </div>
</template>
<script setup>
import { computed, defineComponent, h, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Button from 'primevue/button'
import DataTable from 'primevue/datatable'
import Column from 'primevue/column'
import Tag from 'primevue/tag'
import InputText from 'primevue/inputtext'
import InputNumber from 'primevue/inputnumber'
import Select from 'primevue/select'
import Textarea from 'primevue/textarea'
import DatePicker from 'primevue/datepicker'
import Skeleton from 'primevue/skeleton'
import IconField from 'primevue/iconfield'
import InputIcon from 'primevue/inputicon'
import { useToast } from 'primevue/usetoast'
import StatCard from '@/components/StatCard.vue'
import Field from '@/components/Field.vue'
import EmptyState from '@/components/EmptyState.vue'
import { usePageMemory } from '@/utils/nav'
import BackLink from '@/components/BackLink.vue'
import http from '@/api/http'
import { useAuth } from '@/stores/auth'
import { npr, label, dateTime, initials } from '@/utils/format'

const Avatar = defineComponent({
  props: { photo: String, name: String, size: { type: String, default: 'sm' } },
  setup(props) {
    const failed = ref(false)
    watch(() => props.photo, () => { failed.value = false })
    return () => {
      const s = props.size === 'lg' ? 'w-14 h-14 text-base' : 'w-9 h-9 text-xs'
      return props.photo && !failed.value
        ? h('img', { src: props.photo, alt: '', class: `${s} rounded-full object-cover bg-slate-100 shrink-0`, onError: () => { failed.value = true } })
        : h('div', { class: `${s} rounded-full bg-teal-50 text-teal-700 grid place-items-center font-semibold shrink-0`, 'aria-hidden': 'true' }, initials(props.name))
    }
  },
})

const auth = useAuth(); const route = useRoute(); const router = useRouter(); const toast = useToast()
const canManage = computed(() => auth.can('accounts.manage'))
const patientId = computed(() => route.params.id || null)

// ---------- helpers ----------
function newKey() {
  if (window.crypto?.randomUUID) return window.crypto.randomUUID()
  const b = new Uint8Array(16)
  if (window.crypto?.getRandomValues) window.crypto.getRandomValues(b)
  else for (let i = 0; i < 16; i++) b[i] = Math.floor(Math.random() * 256)
  return Array.from(b, (x) => x.toString(16).padStart(2, '0')).join('')
}
const ym = (d) => (d ? `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}` : null)
const monthLabel = (v) => { if (!v) return ''; const [y, mo] = v.split('-').map(Number); return new Date(y, mo - 1, 1).toLocaleDateString('en-GB', { month: 'long', year: 'numeric' }) }
const firstOfMonth = () => { const n = new Date(); return new Date(n.getFullYear(), n.getMonth(), 1) }
const errs = (e) => Object.fromEntries(Object.entries(e.errors || {}).map(([k, v]) => [k, Array.isArray(v) ? v[0] : v]))

// ---------- search ----------
const q = ref(''); const results = ref([]); const searching = ref(false); const searchOpen = ref(!route.params.id)
usePageMemory('accounts', () => ({ q: q.value }), (s) => { q.value = s.q })
let seq = 0
async function search() {
  const my = ++seq; searching.value = true
  try { const r = await http.get('/accounts/patients', { params: { q: q.value.trim() || undefined } }); if (my === seq) results.value = r.data || [] } catch (e) { if (my === seq) toast.add({ severity: 'error', summary: 'Search failed', detail: e.message, life: 4000 }) } finally { if (my === seq) searching.value = false }
}
let t0; function debounced() { clearTimeout(t0); t0 = setTimeout(search, 300) }
function select(id) { searchOpen.value = false; router.push(`/accounts/${id}`) }

// ---------- ledger ----------
const ledger = ref(null); const loadingLedger = ref(false); const ledgerError = ref('')
const p = computed(() => ledger.value?.patient || {})
const t = computed(() => ledger.value?.totals || { charged: 0, paid: 0, balance: 0 })
const categoryOptions = computed(() => Object.entries(ledger.value?.categories || {}).map(([value, l]) => ({ value, label: l })))
async function loadLedger() {
  const id = patientId.value; if (!id) return
  loadingLedger.value = true; ledgerError.value = ''
  try { const r = await http.get(`/accounts/patients/${id}`); if (String(id) === String(patientId.value)) ledger.value = r.data } catch (e) { ledgerError.value = e.status === 404 ? 'This patient was not found.' : e.message } finally { loadingLedger.value = false }
}

// ---------- charge form ----------
const charge = reactive({ category: 'monthly_fee', month: firstOfMonth(), description: '', amount: null, descTouched: false, key: newKey() })
const chargeErr = ref({}); const savingCharge = ref(false)
const isMonthly = computed(() => charge.category === 'monthly_fee')
const monthTaken = computed(() => (isMonthly.value && charge.month && (ledger.value?.charged_months || []).includes(ym(charge.month)) ? `A monthly fee has already been recorded for ${monthLabel(ym(charge.month))}.` : ''))
function autoDescription() {
  if (charge.descTouched) return
  charge.description = isMonthly.value && charge.month ? `Monthly fee for ${monthLabel(ym(charge.month))}` : ''
}
function onCategory() {
  if (isMonthly.value) { if (!charge.month) charge.month = firstOfMonth(); if (charge.amount === null && p.value.monthly_fee) charge.amount = p.value.monthly_fee }
  autoDescription()
}
function onMonth() { autoDescription() }
function resetCharge() {
  Object.assign(charge, { category: 'monthly_fee', month: firstOfMonth(), description: '', amount: p.value.monthly_fee ?? null, descTouched: false, key: newKey() })
  chargeErr.value = {}; autoDescription()
}
async function saveCharge() {
  chargeErr.value = {}
  const local = {}
  if (!charge.category) local.category = 'Select a charge category.'
  if (isMonthly.value && !charge.month) local.billing_month = 'Choose the month covered by this monthly fee.'
  if (!charge.description?.trim()) local.description = 'Enter a description.'
  if (!charge.amount || charge.amount <= 0) local.amount = 'Enter a positive amount with up to two decimal places.'
  if (Object.keys(local).length || monthTaken.value) { chargeErr.value = local; return }
  if (savingCharge.value) return; savingCharge.value = true
  try {
    const r = await http.post(`/accounts/patients/${patientId.value}/charges`, {
      category: charge.category, billing_month: isMonthly.value ? ym(charge.month) : null,
      description: charge.description.trim(), amount: Number(charge.amount).toFixed(2),
    }, { headers: { 'Idempotency-Key': charge.key } })
    toast.add({ severity: 'success', summary: r.message || 'Charge recorded.', life: 3000 })
    await loadLedger(); resetCharge(); refreshRow()
  } catch (e) {
    chargeErr.value = errs(e)
    if (!Object.keys(chargeErr.value).length) toast.add({ severity: 'error', summary: 'Could not record charge', detail: e.message, life: 5000 })
  } finally { savingCharge.value = false }
}

// ---------- payment form ----------
const pay = reactive({ amount: null, method: 'Cash', reference: '', notes: '', key: newKey() })
const payErr = ref({}); const savingPayment = ref(false)
function resetPayment() { Object.assign(pay, { amount: null, method: ledger.value?.methods?.[0] || 'Cash', reference: '', notes: '', key: newKey() }); payErr.value = {} }
async function savePayment() {
  payErr.value = {}
  const local = {}
  if (!pay.amount || pay.amount <= 0) local.amount = 'Enter a positive payment amount with up to two decimal places.'
  else if (Math.round(pay.amount * 100) > Math.round(t.value.balance * 100)) local.amount = `Payment exceeds the remaining patient balance (${npr(t.value.balance)}).`
  if (!pay.method) local.method = 'Select a valid payment method.'
  if (Object.keys(local).length) { payErr.value = local; return }
  if (savingPayment.value) return; savingPayment.value = true
  try {
    const r = await http.post(`/accounts/patients/${patientId.value}/payments`, {
      amount: Number(pay.amount).toFixed(2), method: pay.method, reference: pay.reference?.trim() || null, notes: pay.notes?.trim() || null,
    }, { headers: { 'Idempotency-Key': pay.key } })
    toast.add({ severity: 'success', summary: r.message || 'Payment recorded.', life: 3000 })
    await loadLedger(); resetPayment(); refreshRow()
  } catch (e) {
    payErr.value = errs(e)
    if (!Object.keys(payErr.value).length) toast.add({ severity: 'error', summary: 'Could not record payment', detail: e.message, life: 5000 })
  } finally { savingPayment.value = false }
}

// Keep the balance in the search results in step after a new entry.
function refreshRow() {
  const row = results.value.find((r) => String(r.id) === String(patientId.value))
  if (row && ledger.value) row.balance = ledger.value.totals.balance
}

watch(patientId, async (id) => {
  ledger.value = null; chargeErr.value = {}; payErr.value = {}
  if (!id) { searchOpen.value = true; return }
  await loadLedger()
  resetCharge(); resetPayment()
}, { immediate: true })
onMounted(search)
</script>
