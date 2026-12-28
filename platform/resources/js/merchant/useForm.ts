import { ref } from 'vue';
import type { Ref } from 'vue';
import { RequestError } from './api';
import type { FieldErrors } from './api';

export interface FormState {
  busy: Ref<boolean>;
  errors: Ref<FieldErrors>;
  problem: Ref<string>;
  notice: Ref<string>;
  submit: (work: () => Promise<string>) => Promise<void>;
}

/** Runs one request at a time and keeps what the form has to show about it. `work` returns the success message. */
export function useForm(): FormState {
  const busy = ref(false);
  const errors = ref<FieldErrors>({});
  const problem = ref('');
  const notice = ref('');

  async function submit(work: () => Promise<string>): Promise<void> {
    if (busy.value) return;
    busy.value = true;
    errors.value = {};
    problem.value = '';
    notice.value = '';
    try {
      notice.value = await work();
    } catch (error) {
      const refused = error instanceof RequestError ? error : new RequestError('Something went wrong. Reload the page.');
      errors.value = refused.fields;
      problem.value = refused.message;
    } finally {
      busy.value = false;
    }
  }

  return { busy, errors, problem, notice, submit };
}
