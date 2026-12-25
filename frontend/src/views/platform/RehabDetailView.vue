<template>
  <div v-if="r" class="space-y-6">
    <BackLink to="/platform/rehabs" class="text-sm text-slate-500 hover:text-slate-700"><i class="pi pi-arrow-left text-xs" /> All rehabs</BackLink>
    <div class="card card-pad flex flex-wrap items-center gap-5">
      <div class="w-16 h-16 rounded-2xl bg-gradient-to-br from-teal-500 to-emerald-600 text-white grid place-items-center text-lg font-bold shadow-lg shadow-teal-600/20">{{ r.code }}</div>
      <div class="flex-1 min-w-[220px]">
        <div class="flex items-center gap-3"><h1 class="page-title">{{ r.name }}</h1><Tag v-if="r.status === 'active'" severity="success" value="Active" /><Tag v-else-if="r.suspension_type === 'payment'" severity="warn" value="On hold (unpaid)" /><Tag v-else severity="danger" value="Suspended" /></div>
        <p class="page-sub">{{ r.name_ne }} <span v-if="r.address">· {{ r.address }}</span></p>
        <p v-if="r.status === 'suspended'" class="text-sm mt-1" :class="r.suspension_type === 'payment' ? 'text-amber-700' : 'text-rose-600'">
          {{ r.suspension_type === 'payment' ? 'On hold until paid' : 'Suspended' }}<span v-if="r.suspended_at"> since {{ dateTime(r.suspended_at) }}</span>: {{ r.suspended_reason }}. Staff cannot sign in; all data is kept.</p>
      </div>
      <div class="flex gap-2">
        <Button label="Edit" icon="pi pi-pencil" severity="secondary" outlined @click="openEdit" />
        <Button v-if="r.status === 'active'" label="Hold / suspend" icon="pi pi-pause" severity="danger" outlined @click="openSuspend" />
        <Button v-else label="Resume access" icon="pi pi-play" @click="setStatus('active')" />
      </div>
    </div>
    <div class="grid sm:grid-cols-3 gap-4">
      <button type="button" class="text-left hover:-translate-y-0.5 transition" @click="list = 'staff'; scrollToLists()"><StatCard label="Active staff" :value="r.staff_count" hint="Click to see the list" icon="pi-id-card" tone="blue" /></button>
      <button type="button" class="text-left hover:-translate-y-0.5 transition" @click="list = 'patients'; scrollToLists()"><StatCard label="Patients" :value="r.patients_total" :hint="`${r.patients_in_treatment} in treatment · click to see the list`" icon="pi-users" tone="violet" /></button>
      <StatCard label="ID prefix" :value="r.code" icon="pi-hashtag" hint="Used in staff and patient IDs" />
    </div>

    <div class="card card-pad">
      <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <div class="section-title"><i class="pi pi-calendar text-teal-600" /> Software subscription <SubscriptionTag :state="sub.state" class="ml-2" /></div>
        <Button :label="sub.expires_at ? 'Edit / renew' : 'Set subscription'" icon="pi pi-calendar-plus" severity="secondary" outlined size="small" @click="openSub" />
      </div>
      <div v-if="!sub.expires_at" class="text-sm text-slate-500">No subscription recorded yet for this rehab.</div>
      <div v-else class="grid sm:grid-cols-2 lg:grid-cols-5 gap-4 text-sm">
        <div><div class="text-slate-500 text-xs">Plan</div><div class="font-medium">{{ sub.plan }}</div><div v-if="sub.fee" class="text-xs text-slate-500">{{ npr(sub.fee) }}</div></div>
        <div><div class="text-slate-500 text-xs">Started</div><div class="font-medium">{{ dateTime(sub.starts_at) }}</div></div>
        <div><div class="text-slate-500 text-xs">Payment due</div><div class="font-medium">{{ sub.due_at ? dateTime(sub.due_at) : '—' }}</div></div>
        <div><div class="text-slate-500 text-xs">Expires</div><div class="font-medium">{{ dateTime(sub.expires_at) }}</div>
          <div class="text-xs" :class="sub.days_left < 0 ? 'text-rose-600' : sub.days_left <= 15 ? 'text-amber-600' : 'text-slate-500'">{{ sub.days_left < 0 ? `Expired ${-sub.days_left} days ago` : `${sub.days_left} days left` }}</div></div>
        <div><div class="text-slate-500 text-xs">Notes</div><div>{{ sub.notes || '—' }}</div></div>
      </div>
    </div>
    <div class="grid lg:grid-cols-2 gap-6">
      <div class="card card-pad">
        <div class="section-title mb-4"><i class="pi pi-info-circle text-teal-600" /> Contact</div>
        <dl class="grid grid-cols-[130px_1fr] gap-y-2.5 text-sm">
          <dt class="text-slate-500">Email</dt><dd>{{ r.email || '—' }}</dd>
          <dt class="text-slate-500">Phone</dt><dd>{{ r.phone || '—' }}</dd>
          <dt class="text-slate-500">PAN / VAT</dt><dd>{{ r.pan_vat_number || '—' }}</dd>
          <dt class="text-slate-500">Created</dt><dd>{{ dateTime(r.created_at) }}</dd>
        </dl>
      </div>
      <div class="card">
        <div class="px-6 py-4 border-b border-slate-100 section-title"><i class="pi pi-user text-teal-600" /> Rehab administrators</div>
        <div v-for="a in r.admins" :key="a.id" class="px-6 py-3.5 flex items-center gap-3 border-b last:border-0 border-slate-100">
          <div class="flex-1"><div class="font-medium">{{ a.name }} <span class="text-xs text-slate-400">{{ a.staff_code }}</span></div>
            <div class="text-xs text-slate-500">{{ a.email }} · last sign-in {{ a.last_login_at ? dateTime(a.last_login_at) : 'never' }}</div></div>
          <Tag v-if="a.two_factor_confirmed_at" severity="success" value="2FA app" /><Tag v-if="a.fixed_code_set" severity="info" value="Permanent code" />
          <Button label="Set 2FA code" size="small" severity="secondary" text @click="openOtp(a)" />
          <Button label="Reset sign-in" size="small" severity="secondary" text @click="openReset(a)" />
        </div>
      </div>
    </div>

    <div ref="listsEl" class="space-y-4 scroll-mt-24">
      <SelectButton v-model="list" :options="[{ l: 'Staff', v: 'staff' }, { l: 'Patients', v: 'patients' }]" optionLabel="l" optionValue="v" :allowEmpty="false" />
      <PlatformStaffTable v-if="list === 'staff'" :rehabId="r.id" />
      <PlatformPatientsTable v-else :rehabId="r.id" />
    </div>

    <Dialog v-model:visible="showSub" modal header="Software subscription" :style="{ width: '600px' }" :breakpoints="{ '660px': '95vw' }">
      <form class="grid sm:grid-cols-2 gap-4" @submit.prevent="saveSub">
        <Field label="Plan *" :error="errors.subscription_plan"><InputText v-model="subForm.subscription_plan" placeholder="Yearly" /></Field>
        <Field label="Fee (NPR)" :error="errors.subscription_fee"><InputNumber v-model="subForm.subscription_fee" :min="0" :maxFractionDigits="2" /></Field>
        <Field label="Start date and time *" :error="errors.subscription_starts_at"><InputText v-model="subForm.subscription_starts_at" type="datetime-local" /></Field>
        <Field label="Expiry date and time *" :error="errors.subscription_expires_at"><InputText v-model="subForm.subscription_expires_at" type="datetime-local" /></Field>
        <Field label="Next payment due" :error="errors.subscription_due_at"><InputText v-model="subForm.subscription_due_at" type="datetime-local" /></Field>
        <Field label="Notes" :error="errors.subscription_notes"><InputText v-model="subForm.subscription_notes" maxlength="255" /></Field>
        <div v-if="r.suspension_type === 'payment' && r.status === 'suspended'" class="sm:col-span-2 flex items-center gap-2 p-3 rounded-xl bg-amber-50 text-amber-800 text-sm">
          <Checkbox v-model="subForm.resume" binary inputId="sub-resume" /><label for="sub-resume">Payment received — resume access for staff now</label></div>
        <p class="sm:col-span-2 text-xs text-slate-500">Status is worked out automatically: expired after the expiry time, payment due once the due time passes, expiring soon in the last 15 days, and suspended while the rehab is suspended.</p>
        <div class="sm:col-span-2 flex justify-end gap-2"><Button label="Cancel" text severity="secondary" @click="showSub = false" /><Button type="submit" label="Save subscription" :loading="busy" /></div>
      </form>
    </Dialog>

    <Dialog v-model:visible="showEdit" modal header="Edit rehab" :style="{ width: '640px' }" :breakpoints="{ '700px': '95vw' }">
      <form class="grid sm:grid-cols-2 gap-4" @submit.prevent="save">
        <Field label="Name *" :error="errors.name"><InputText v-model="edit.name" /></Field>
        <Field label="Name in Nepali" :error="errors.name_ne"><InputText v-model="edit.name_ne" /></Field>
        <Field label="Email" :error="errors.email"><InputText v-model="edit.email" /></Field>
        <Field label="Phone" :error="errors.phone"><InputText v-model="edit.phone" /></Field>
        <Field label="PAN / VAT" :error="errors.pan_vat_number"><InputText v-model="edit.pan_vat_number" /></Field>
        <Field label="Address" :error="errors.address"><InputText v-model="edit.address" /></Field>
        <div class="sm:col-span-2 flex justify-end gap-2"><Button label="Cancel" text severity="secondary" @click="showEdit = false" /><Button type="submit" label="Save" :loading="busy" /></div>
      </form>
    </Dialog>
    <Dialog v-model:visible="showSuspend" modal header="Hold or suspend rehab" :style="{ width: '520px' }" :breakpoints="{ '580px': '95vw' }">
      <p class="text-sm text-slate-600 mb-4">All staff of {{ r.name }} are signed out and cannot sign in until you resume. Nothing is deleted.</p>
      <div class="space-y-2 mb-4">
        <label v-for="o in suspendTypes" :key="o.v" class="flex gap-3 items-start p-3 rounded-xl border cursor-pointer" :class="suspendType === o.v ? 'border-teal-500 bg-teal-50/50' : 'border-slate-200'">
          <RadioButton v-model="suspendType" :value="o.v" :inputId="'st-' + o.v" class="mt-0.5" />
          <span><span class="block font-medium text-slate-800">{{ o.t }}</span><span class="block text-xs text-slate-500">{{ o.d }}</span></span>
        </label>
      </div>
      <Field :label="suspendType === 'payment' ? 'Note (optional)' : 'Reason *'" :error="errors.reason || errors.type"><Textarea v-model="reason" rows="2" autoResize :placeholder="suspendType === 'payment' ? 'Subscription payment pending' : ''" /></Field>
      <div class="flex justify-end gap-2 mt-4"><Button label="Cancel" text severity="secondary" @click="showSuspend = false" />
        <Button :label="suspendType === 'payment' ? 'Put on hold' : 'Suspend'" :icon="suspendType === 'payment' ? 'pi pi-pause' : 'pi pi-ban'" severity="danger" :loading="busy" @click="setStatus('suspended')" /></div>
    </Dialog>
    <Dialog v-model:visible="showOtp" modal :header="`Permanent 2FA code for ${otpUser?.name}`" :style="{ width: '440px' }">
      <p class="text-sm text-slate-600 mb-3">This admin can sign in with this 6-digit code every time (their authenticator app also still works). Share it privately. Leave empty and save to remove it.</p>
      <Field label="6-digit code" :error="errors.code"><InputText v-model="otpCode" maxlength="6" inputmode="numeric" placeholder="6 digits" aria-label="6-digit code" /></Field>
      <div class="flex justify-end gap-2 mt-4"><Button label="Cancel" text severity="secondary" @click="showOtp = false" /><Button label="Save code" :loading="busy" @click="saveOtp" /></div>
    </Dialog>

    <Dialog v-model:visible="showReset" modal :header="`Reset sign-in for ${resetUser?.name}`" :style="{ width: '480px' }">
      <p class="text-sm text-slate-600 mb-3">Sets a temporary password, unlocks the account and clears two-factor. They must set new ones at next sign-in.</p>
      <div class="space-y-3"><Field label="Temporary password" :error="errors.password"><Password v-model="pw.password" toggleMask /></Field>
        <Field label="Confirm"><Password v-model="pw.password_confirmation" :feedback="false" toggleMask /></Field></div>
      <div class="flex justify-end gap-2 mt-4"><Button label="Cancel" text severity="secondary" @click="showReset = false" /><Button label="Reset" :loading="busy" @click="reset" /></div>
    </Dialog>
  </div>
  <div v-else class="space-y-6">
    <BackLink to="/platform/rehabs" class="text-sm text-slate-500 hover:text-slate-700"><i class="pi pi-arrow-left text-xs" /> All rehabs</BackLink>
    <div v-if="loadError" class="card"><EmptyState icon="pi-exclamation-triangle" title="Could not load this rehab" :text="loadError" /></div>
    <div v-else class="card card-pad"><Skeleton height="2rem" class="mb-3" /><Skeleton height="8rem" /></div>
  </div>
</template>
<script setup>
import { computed, nextTick, onMounted, reactive, ref } from 'vue'
import { useRoute } from 'vue-router'
import Button from 'primevue/button'
import Tag from 'primevue/tag'
import Dialog from 'primevue/dialog'
import InputText from 'primevue/inputtext'
import Textarea from 'primevue/textarea'
import Password from 'primevue/password'
import InputNumber from 'primevue/inputnumber'
import RadioButton from 'primevue/radiobutton'
import Checkbox from 'primevue/checkbox'
import SelectButton from 'primevue/selectbutton'
import SubscriptionTag from '@/components/platform/SubscriptionTag.vue'
import PlatformStaffTable from '@/components/platform/PlatformStaffTable.vue'
import PlatformPatientsTable from '@/components/platform/PlatformPatientsTable.vue'
import { useToast } from 'primevue/usetoast'
import StatCard from '@/components/StatCard.vue'
import Field from '@/components/Field.vue'
import EmptyState from '@/components/EmptyState.vue'
import Skeleton from 'primevue/skeleton'
import BackLink from '@/components/BackLink.vue'
import http from '@/api/http'
import { dateTime, label, npr } from '@/utils/format'
const route = useRoute(); const toast = useToast()
const r = ref(null); const busy = ref(false); const errors = ref({})
const showEdit = ref(false); const edit = reactive({}); const showSuspend = ref(false); const reason = ref('')
const showReset = ref(false); const resetUser = ref(null); const pw = reactive({ password: '', password_confirmation: '' })
const loadError = ref('')
const load = async () => {
  loadError.value = ''
  try { r.value = (await http.get(`/platform/rehabs/${route.params.id}`)).data } catch (e) { loadError.value = e.status === 404 ? 'This rehab was not found.' : e.message }
}
function openEdit() { Object.assign(edit, { name: r.value.name, name_ne: r.value.name_ne, email: r.value.email, phone: r.value.phone, pan_vat_number: r.value.pan_vat_number, address: r.value.address }); errors.value = {}; showEdit.value = true }
async function run(fn, after) { if (busy.value) return; busy.value = true; errors.value = {}; try { const res = await fn(); toast.add({ severity: 'success', summary: 'Done', detail: res.message, life: 4000 }); after?.(); await load() } catch (e) { errors.value = e.errors } finally { busy.value = false } }
const save = () => run(() => http.put(`/platform/rehabs/${r.value.id}`, edit), () => (showEdit.value = false))
const suspendType = ref('payment')
const suspendTypes = [
  { v: 'payment', t: 'Hold until the subscription is paid', d: 'Temporary. Resume with one click, or tick "payment received" when you renew the subscription.' },
  { v: 'other', t: 'Suspend for another reason', d: 'For any other problem. A reason is required.' },
]
function openSuspend() { suspendType.value = 'payment'; reason.value = ''; errors.value = {}; showSuspend.value = true }
const setStatus = (status) => run(() => http.put(`/platform/rehabs/${r.value.id}/status`, status === 'active' ? { status } : { status, type: suspendType.value, reason: reason.value }), () => { showSuspend.value = false; reason.value = '' })
const showOtp = ref(false); const otpUser = ref(null); const otpCode = ref('')
function openOtp(a) { otpUser.value = a; otpCode.value = ''; errors.value = {}; showOtp.value = true }
const saveOtp = () => run(() => http.put(`/platform/rehabs/${r.value.id}/admins/${otpUser.value.id}/fixed-otp`, { code: otpCode.value.trim() || null }), () => (showOtp.value = false))
function openReset(a) { resetUser.value = a; pw.password = ''; pw.password_confirmation = ''; errors.value = {}; showReset.value = true }
const reset = () => run(() => http.put(`/platform/rehabs/${r.value.id}/admins/${resetUser.value.id}/reset`, pw), () => (showReset.value = false))
const sub = computed(() => r.value?.subscription || {})
const list = ref('staff'); const listsEl = ref(null)
const scrollToLists = () => nextTick(() => listsEl.value?.scrollIntoView({ behavior: 'smooth' }))
const showSub = ref(false)
const subForm = reactive({ resume: true, subscription_plan: '', subscription_fee: null, subscription_starts_at: '', subscription_expires_at: '', subscription_due_at: '', subscription_notes: '' })
// Server sends ISO time with the Nepal offset; the first 16 characters are the wall-clock time the input needs.
const toInput = (iso) => (iso ? String(iso).slice(0, 16) : '')
const toServer = (v) => (v ? v.replace('T', ' ') : null)
function openSub() {
  Object.assign(subForm, {
    resume: true,
    subscription_plan: sub.value.plan || '', subscription_fee: sub.value.fee !== null && sub.value.fee !== undefined ? Number(sub.value.fee) : null,
    subscription_starts_at: toInput(sub.value.starts_at), subscription_expires_at: toInput(sub.value.expires_at),
    subscription_due_at: toInput(sub.value.due_at), subscription_notes: sub.value.notes || '',
  })
  errors.value = {}; showSub.value = true
}
const saveSub = () => run(() => http.put(`/platform/rehabs/${r.value.id}/subscription`, {
  ...subForm,
  subscription_starts_at: toServer(subForm.subscription_starts_at), subscription_expires_at: toServer(subForm.subscription_expires_at), subscription_due_at: toServer(subForm.subscription_due_at),
}), () => (showSub.value = false))
onMounted(load)
</script>
