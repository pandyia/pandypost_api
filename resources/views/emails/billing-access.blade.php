@extends('emails.layout')

@section('title', $subject)

@section('icon')&#9888;@endsection

@section('greeting')
    Olá, <span style="color: #a78bfa;">{{ $user->name }}</span>!
@endsection

@section('description')
    @foreach ($lines as $line)
        <p style="margin: 0 0 12px 0;">{{ $line }}</p>
    @endforeach
@endsection

@section('action')
    <table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%">
        <tr>
            <td align="center" style="text-align: center;">
                <a href="{{ $billingUrl }}"
                    style="display: inline-block; padding: 14px 32px; border-radius: 10px; background: #7c3aed; color: #ffffff; font-weight: bold; text-decoration: none;">Abrir cobrança</a>
            </td>
        </tr>
    </table>
@endsection

@section('fallbackUrl'){{ $billingUrl }}@endsection

@section('footerText')
    Você recebeu este e-mail por ser o responsável pela assinatura de {{ $workspaceName }}.
@endsection
