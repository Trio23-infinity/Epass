<?php
/**
 * Builds the HTML email body for a hostel student late-return alert.
 * Expected keys in $data:
 *   rt_name, hostel_label, request_id, student_name, reg_no, department, year,
 *   room_no, purpose, went_out, promised_return, grace_until, actual_return,
 *   delay_text, dashboard_url, gcoe_logo_src, epass_logo_src
 */
function renderLateReturnEmailHtml(array $data): string {
    $e = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $rows = [
        ['Student Name', $data['student_name'] ?? ''],
        ['Register No', $data['reg_no'] ?? ''],
        ['Department &amp; Year', trim(($data['department'] ?? '') . ' · ' . ($data['year'] ?? '') . ' Yr', ' ·')],
        ['Room No', $data['room_no'] ?: 'N/A'],
        ['Purpose', $data['purpose'] ?? ''],
        ['Went Out (Date &amp; Time)', $data['went_out'] ?? 'N/A'],
        ['Promised Return', $data['promised_return'] ?? 'N/A'],
        ['Permitted Until (+1 Hr Grace)', $data['grace_until'] ?? 'N/A'],
        ['Actual Return (Came Inside)', $data['actual_return'] ?? 'N/A'],
        ['Delay Time', $data['delay_text'] ?? 'N/A'],
    ];

    $rowsHtml = '';
    foreach ($rows as $idx => [$label, $val]) {
        $bg = ($idx % 2 === 1) ? '#faf7fb' : '#ffffff';
        $valColor = ($label === 'Delay Time') ? '#b91c1c' : '#1f1624';
        $rowsHtml .= '<tr style="background:' . $bg . ';">'
            . '<td style="padding:11px 14px;border-bottom:1px solid #ede5f0;font-size:13px;color:#5c4b66;width:40%;">' . $label . '</td>'
            . '<td style="padding:11px 14px;border-bottom:1px solid #ede5f0;font-size:13px;font-weight:700;color:' . $valColor . ';">' . $e($val) . '</td>'
            . '</tr>';
    }

    return '<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0"></head>
<body style="margin:0;padding:0;background:#f5f1f6;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Arial,sans-serif;color:#1f1624;">
  <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f5f1f6;padding:24px 12px;">
    <tr>
      <td align="center">
        <table role="presentation" width="640" cellspacing="0" cellpadding="0" style="max-width:640px;width:100%;background:#ffffff;border:1px solid #e6dce9;border-radius:14px;overflow:hidden;">
          <!-- Header with Both Logos -->
          <tr>
            <td style="padding:16px 24px;border-bottom:1px solid #ede5f0;background:#ffffff;">
              <table role="presentation" width="100%" cellspacing="0" cellpadding="0">
                <tr>
                  <td align="left" valign="middle">
                    <img src="' . $e($data['gcoe_logo_src']) . '" alt="Grace College of Engineering" style="height:44px;width:auto;display:block;">
                  </td>
                  <td align="right" valign="middle">
                    <img src="' . $e($data['epass_logo_src']) . '" alt="Grace E-Pass" style="height:44px;width:auto;display:block;border-radius:8px;">
                  </td>
                </tr>
              </table>
            </td>
          </tr>

          <!-- Banner Title -->
          <tr>
            <td style="padding:22px 24px 18px;background:#faf7fb;border-bottom:1px solid #ede5f0;">
              <div style="font-size:11px;font-weight:700;letter-spacing:0.06em;text-transform:uppercase;color:#7a1848;margin-bottom:6px;">
                GRACE E-PASS &middot; LATE RETURN ALERT
              </div>
              <div style="font-size:22px;font-weight:800;color:#18101c;line-height:1.25;margin-bottom:6px;">
                Hostel Student Late Return Notice
              </div>
              <div style="font-size:13.5px;color:#5c4b66;">
                Gate Verification Alert &middot; <strong>' . $e($data['hostel_label']) . '</strong>
              </div>
            </td>
          </tr>

          <!-- Greeting & Note -->
          <tr>
            <td style="padding:22px 24px 10px;">
              <p style="margin:0 0 10px;font-size:14px;color:#1f1624;">Dear <strong>' . $e($data['rt_name']) . '</strong>,</p>
              <p style="margin:0 0 16px;font-size:13.5px;line-height:1.6;color:#4a3b53;">
                Please take note that <strong>' . $e($data['student_name']) . '</strong> (' . $e($data['reg_no']) . ') came back inside the campus after the permitted return time (including the 1-hour grace period). Kindly review the details below and check the RT Dashboard.
              </p>

              <!-- Highlighted Note Box -->
              <div style="background:#fef9eb;border:1px solid #f0d78c;border-radius:10px;padding:12px 16px;margin-bottom:18px;font-size:13px;color:#5c4308;">
                <strong>Late Return Note:</strong> Student arrived <strong>' . $e($data['delay_text']) . '</strong> after the 1-hour grace deadline.
              </div>

              <!-- 3-Column Summary Strip -->
              <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="border:1px solid #e6dce9;border-radius:10px;margin-bottom:20px;overflow:hidden;">
                <tr>
                  <td width="33%" align="center" style="padding:14px 8px;border-right:1px solid #e6dce9;">
                    <div style="font-size:16px;font-weight:800;color:#7a1848;">EPASS-' . $e($data['request_id']) . '</div>
                    <div style="font-size:10px;font-weight:700;letter-spacing:0.05em;color:#7c6d85;margin-top:3px;">REQUEST ID</div>
                  </td>
                  <td width="34%" align="center" style="padding:14px 8px;border-right:1px solid #e6dce9;">
                    <div style="font-size:16px;font-weight:800;color:#b91c1c;">' . $e($data['delay_text']) . '</div>
                    <div style="font-size:10px;font-weight:700;letter-spacing:0.05em;color:#7c6d85;margin-top:3px;">DELAY TIME</div>
                  </td>
                  <td width="33%" align="center" style="padding:14px 8px;">
                    <div style="font-size:16px;font-weight:800;color:#15803d;">' . $e($data['room_no'] ? 'Room ' . $data['room_no'] : 'Hostel') . '</div>
                    <div style="font-size:10px;font-weight:700;letter-spacing:0.05em;color:#7c6d85;margin-top:3px;">HOSTEL ROOM</div>
                  </td>
                </tr>
              </table>

              <!-- Details Table -->
              <div style="font-size:13.5px;font-weight:800;color:#1f1624;margin-bottom:8px;">Student &amp; Return Details</div>
              <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="border:1px solid #e6dce9;border-radius:10px;overflow:hidden;margin-bottom:22px;">
                <tr style="background:#faf7fb;">
                  <th align="left" style="padding:10px 14px;border-bottom:1px solid #e6dce9;font-size:11px;font-weight:700;letter-spacing:0.05em;color:#7c6d85;">FIELD</th>
                  <th align="left" style="padding:10px 14px;border-bottom:1px solid #e6dce9;font-size:11px;font-weight:700;letter-spacing:0.05em;color:#7c6d85;">DETAILS</th>
                </tr>
                ' . $rowsHtml . '
              </table>

              <!-- CTA Button -->
              <table role="presentation" width="100%" cellspacing="0" cellpadding="0">
                <tr>
                  <td align="center" style="padding:4px 0 18px;">
                    <a href="' . $e($data['dashboard_url']) . '" style="display:inline-block;background:#7a1848;color:#ffffff;text-decoration:none;font-size:14px;font-weight:700;padding:12px 26px;border-radius:10px;">
                      Return to RT Dashboard
                    </a>
                  </td>
                </tr>
              </table>
            </td>
          </tr>

          <!-- Footer -->
          <tr>
            <td style="padding:14px 24px;background:#7a1848;color:#ffffff;text-align:center;font-size:12px;">
              Grace E-Pass &middot; Grace College of Engineering, Tuticorin
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>';
}
