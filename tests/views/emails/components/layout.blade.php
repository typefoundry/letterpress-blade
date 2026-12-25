<Html>
    <Head><Style href="emails/css/order.css" /></Head>
    <Body>
        <Container class="sheet">{{ $slot }}</Container>
        @isset($footer)
            <Container>{{ $footer }}</Container>
        @endisset
    </Body>
</Html>
