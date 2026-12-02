import { computed, onMounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { ElMessage } from 'element-plus';
import type { FormRules } from 'element-plus';
import { useLoading } from '@sa/hooks';
import { fetchAuthChangePassword, fetchAuthChangePasswordByCurrent } from '@/service/api/auth';
import { useAuthStore } from '@/store/modules/auth';
import { useCaptcha } from '@/hooks/business/captcha';
import { useForm, useFormRules } from '@/hooks/common/form';
import { $t } from '@/locales';

export type PasswordStrength = 'none' | 'weak' | 'medium' | 'strong';

export interface ChangePasswordModel {
  phone: string;
  code: string;
  currentPassword: string;
  password: string;
  confirmPassword: string;
}

function maskPhone(phone: string) {
  if (phone.length < 7) return phone;
  return `${phone.slice(0, 3)}****${phone.slice(-4)}`;
}

function extractApiErrorMessage(err: unknown): string {
  const e = err as {
    response?: { data?: { message?: string; errors?: Record<string, string[]> } };
    message?: string;
  };
  const data = e?.response?.data;
  if (data?.errors) {
    const first = Object.values(data.errors).flat()[0];
    if (first) return first;
  }
  if (data?.message) return data.message;
  return e?.message || '请求失败';
}

export function getPasswordStrength(password: string): PasswordStrength {
  if (!password) return 'none';
  if (password.length < 6) return 'weak';
  if (password.length <= 10) return 'medium';
  return 'strong';
}

export function useChangePassword() {
  const router = useRouter();
  const authStore = useAuthStore();
  const { formRef, validate } = useForm();
  const { formRules, createConfirmPwdRule } = useFormRules();
  const { label, isCounting, loading: sendingCode, getCaptcha, stop } = useCaptcha();
  const { loading: submitting, startLoading: startSubmit, endLoading: endSubmit } = useLoading();

  const codeSent = ref(false);

  const model = ref<ChangePasswordModel>({
    phone: '',
    code: '',
    currentPassword: '',
    password: '',
    confirmPassword: '',
  });

  const isForcedMode = computed(() => authStore.userInfo.mustChangePassword);

  const maskedPhone = computed(() => maskPhone(model.value.phone));

  const passwordStrength = computed(() => getPasswordStrength(model.value.password));

  const codeButtonLabel = computed(() => {
    if (sendingCode.value) return '';
    if (isCounting.value) return label.value;
    return '获取验证码';
  });

  const codeCountdownLabel = computed(() => {
    if (isCounting.value) {
      const match = label.value.match(/(\d+)/);
      return match ? `${match[1]}s` : label.value;
    }
    return '';
  });

  const rules = computed<FormRules<ChangePasswordModel>>(() => {
    const base: FormRules<ChangePasswordModel> = {
      password: formRules.pwd,
      confirmPassword: createConfirmPwdRule(computed(() => model.value.password)),
    };

    if (isForcedMode.value) {
      base.currentPassword = formRules.pwd;
      return base;
    }

    return {
      ...base,
      code: formRules.code,
    };
  });

  watch(
    () => model.value.password,
    () => {
      if (model.value.confirmPassword) {
        formRef.value?.validateField('confirmPassword').catch(() => undefined);
      }
    },
  );

  async function initAccountPhone() {
    await authStore.getUserInfo();
    model.value.phone = authStore.resolveAccountMobile();
  }

  onMounted(() => {
    initAccountPhone().catch(() => undefined);
  });

  async function handleSendCode() {
    if (!model.value.phone || isCounting.value || sendingCode.value || isForcedMode.value) return;

    await getCaptcha(model.value.phone, 'change_password');
    if (isCounting.value) {
      codeSent.value = true;
    }
  }

  async function handleSubmit() {
    await validate();

    startSubmit();
    try {
      if (isForcedMode.value) {
        await fetchAuthChangePasswordByCurrent({
          current_password: model.value.currentPassword,
          password: model.value.password,
        });
        await authStore.getUserInfo();
        ElMessage.success('密码修改成功，请使用新密码登录');
        stop();
        await router.push('/');
        return;
      }

      await fetchAuthChangePassword({
        mobile: model.value.phone,
        code: model.value.code,
        password: model.value.password,
      });
      ElMessage.success($t('page.userCenter.changePassword.success'));
      stop();
      await authStore.logout();
    } catch (error) {
      ElMessage.error(extractApiErrorMessage(error));
    } finally {
      endSubmit();
    }
  }

  function handleCancel() {
    if (isForcedMode.value) return;
    stop();
    router.back();
  }

  return {
    formRef,
    model,
    rules,
    maskedPhone,
    passwordStrength,
    codeSent,
    codeButtonLabel,
    codeCountdownLabel,
    isCounting,
    sendingCode,
    submitting,
    isForcedMode,
    handleSendCode,
    handleSubmit,
    handleCancel,
  };
}
