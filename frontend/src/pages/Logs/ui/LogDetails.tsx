import { __ } from '@common/helpers/i18nwrap'
import { type LogDetailsType } from '@pages/Logs/data/useFetchLogs'
import storageLabel from '@pages/Logs/ui/storageLabel'
import { Col, Row, Space } from 'antd'

/** Shows one log row's storage, drive name, notes and files; each part appears only when the row has it. */
export default function LogDetails({ details }: { details?: LogDetailsType }) {
  return (
    <Space>
      <Row>
        <Col>
          {(details?.driver || details?.service) &&
            `${__('Storage')}: ${storageLabel(details.driver, details.service)}`}
          {details?.drive && <div>{`${__('Drive')}: ${details.drive}`}</div>}
          {details?.notes?.map(note => (
            <div key={note}>{note}</div>
          ))}
        </Col>
      </Row>
      <hr />
      <Row>
        <Col>
          {details?.files && (
            <>
              <span>Files:</span>
              <li>
                {details.files.map(file => (
                  <ol key={file?.path}>{file?.path}</ol>
                ))}
              </li>
            </>
          )}
        </Col>
      </Row>
    </Space>
  )
}
