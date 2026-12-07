<!DOCTYPE html>
<html lang="en">
<body style="margin:0;padding:24px;background:#f1f5f9;font-family:Arial,Helvetica,sans-serif;color:#0f172a;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:480px;margin:0 auto;background:#ffffff;border-radius:12px;overflow:hidden;">
        <tr>
            <td style="background:#0f172a;padding:20px 28px;color:#60a5fa;font-size:13px;font-weight:bold;letter-spacing:1px;">NAVESTA</td>
        </tr>
        <tr>
            <td style="padding:28px;">
                <p style="margin:0 0 12px;font-size:15px;">Hi {{ $name }},</p>
                <p style="margin:0 0 20px;font-size:15px;">Use this code to sign in to Navesta:</p>
                <p style="margin:0 0 20px;font-size:32px;font-weight:bold;letter-spacing:8px;color:#1d4ed8;">{{ $code }}</p>
                <p style="margin:0 0 8px;font-size:13px;color:#475569;">It expires in {{ $minutes }} minutes. Never share it with anyone, including Navesta staff.</p>
                <p style="margin:0;font-size:13px;color:#475569;">If you didn't try to sign in, you can ignore this email.</p>
            </td>
        </tr>
    </table>
</body>
</html>
