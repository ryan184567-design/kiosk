<!DOCTYPE html>
<html lang="zh-Hant">
<head>
    <meta charset="UTF-8">
    <title>【訪客系統】新訪客預約通知</title>
</head>
<body style="font-family: Arial, 'Microsoft JhengHei', sans-serif; color: #333;">
    <p>您好，</p>
    <p>您有一筆新的訪客預約單，到訪時請出示下方 QR Code 或輸入速通碼。</p>

    <p style="text-align: center; margin: 24px 0;">
        <img src="{{ $message->embedData($qrPng, 'qrcode.png', 'image/png') }}"
             alt="速通碼 QR Code" width="240" height="240">
    </p>

    <p style="text-align: center; font-size: 20px; letter-spacing: 2px;">
        速通碼：<strong>{{ $code }}</strong>
    </p>
</body>
</html>
