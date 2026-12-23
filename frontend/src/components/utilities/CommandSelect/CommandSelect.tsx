import { Select, type SelectProps } from 'antd'

type CommandSelectProps = Omit<SelectProps<string[]>, 'mode' | 'options'> & {
  commands: string[]
}

/** A multiple select of file manager commands; works inside Form.Item (value, onChange and id pass through). */
export default function CommandSelect({ commands, ...selectProps }: CommandSelectProps) {
  return (
    <Select
      mode="multiple"
      allowClear
      {...selectProps} // eslint-disable-line react/jsx-props-no-spreading
      options={commands.map(command => ({ value: command, label: command }))}
    />
  )
}
