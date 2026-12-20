import { useState } from 'react'

import { __ } from '@common/helpers/i18nwrap'
import { Form, Select } from 'antd'

import { type S3Preset, S3_PRESETS } from './s3Presets'

const PRESET_FIELD_ID = 'drive-preset'

/** A provider list that fills the S3 fields with a known starting point and shows a hint for it. */
export default function PresetPicker({ onPick }: { onPick: (preset: S3Preset) => void }) {
  const [hint, setHint] = useState('')

  const handleChange = (presetId: string) => {
    const preset = S3_PRESETS.find(item => item.id === presetId)
    if (preset) {
      onPick(preset)
      setHint(preset.hint)
    }
  }

  return (
    <Form.Item label={__('Preset')} htmlFor={PRESET_FIELD_ID} extra={hint}>
      <Select
        id={PRESET_FIELD_ID}
        placeholder={__('Pick your provider to fill the fields below')}
        options={S3_PRESETS.map(preset => ({ value: preset.id, label: preset.label }))}
        onChange={handleChange}
      />
    </Form.Item>
  )
}
