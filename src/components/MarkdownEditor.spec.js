/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Component test for `MarkdownEditor.vue`: an edit in the editor reaches the
 * parent's change handler through v-model, and a new value from the parent
 * reaches the editor (and is reported back unchanged). The editor itself is
 * stubbed.
 */

import { mount } from '@vue/test-utils'
import MarkdownEditor from './MarkdownEditor.vue'

const EditorStub = {
	name: 'VMdEditor',
	props: ['modelValue'],
	emits: ['update:modelValue'],
	template:
		'<textarea :value="modelValue" @input="$emit(\'update:modelValue\', $event.target.value)" />',
}

/**
 * @param {object} props The props.
 * @return {object} The wrapper.
 */
function editor(props) {
	return mount(MarkdownEditor, {
		props,
		global: { stubs: { VMdEditor: EditorStub } },
	})
}

describe('MarkdownEditor', () => {
	it('calls the change handler with the new content', async () => {
		const onChange = jest.fn()
		const wrapper = editor({
			modelValue: '# Besluit',
			'onUpdate:modelValue': onChange,
		})
		await wrapper.vm.$nextTick()

		await wrapper.find('textarea').setValue('# Besluit\n\nVastgesteld.')

		expect(onChange).toHaveBeenCalledWith('# Besluit\n\nVastgesteld.')
		expect(wrapper.emitted('update:modelValue').at(-1)).toEqual([
			'# Besluit\n\nVastgesteld.',
		])
	})

	it('shows a new value from the parent in the editor', async () => {
		const wrapper = editor({ modelValue: 'oud' })

		await wrapper.setProps({ modelValue: 'nieuw' })

		expect(wrapper.find('textarea').element.value).toBe('nieuw')
		expect(wrapper.emitted('update:modelValue').at(-1)).toEqual(['nieuw'])
	})
})
