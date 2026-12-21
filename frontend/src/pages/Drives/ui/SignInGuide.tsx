import { __ } from '@common/helpers/i18nwrap'
import useCopyToClipboard from '@common/hooks/useCopyToClipboard'
import { Button, Form, Input, Space, Typography } from 'antd'

interface SignInGuideProps {
  steps: string[]
  redirectUrl: string
}

const REDIRECT_FIELD_ID = 'drive-redirect-url'

/** The set-up steps of a sign-in service, and the redirect URL to copy into the service's console. */
export default function SignInGuide({ steps, redirectUrl }: SignInGuideProps) {
  const { copied, copy } = useCopyToClipboard()

  return (
    <>
      <Typography.Paragraph>
        <ol>
          {steps.map(step => (
            <li key={step}>{step}</li>
          ))}
        </ol>
      </Typography.Paragraph>
      <Form.Item
        label={__('Redirect URL')}
        htmlFor={REDIRECT_FIELD_ID}
        extra={__('Add this address as the redirect URL of your app.')}
      >
        <Space.Compact block>
          <Input id={REDIRECT_FIELD_ID} readOnly value={redirectUrl} />
          <Button onClick={() => copy(redirectUrl)}>{copied ? __('Copied') : __('Copy')}</Button>
        </Space.Compact>
      </Form.Item>
    </>
  )
}
