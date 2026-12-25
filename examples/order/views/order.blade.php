<Html syntax="simple">
    <Head title="Your order">
        <Style>
            .sheet { padding: 32px; background-color: var(--color-surface); gap: 16px; }
            .total { font-weight: 700; }
            @media (max-width: 600px) { .sheet { padding: 16px !important; } }
        </Style>
    </Head>
    <Body>
        <Preview>We are packing it.</Preview>
        <Container class="sheet">
            <Heading>Thank you, [[Name|customer]]!</Heading>
            @foreach ($items as $name => $price)
                <Line :$name :$price />
            @endforeach
            <Line name="Total" :price="array_sum($items)" class="total" />
            <Button :href="$url">Track the order</Button>
            <Text><Anchor :href="$letterpress->unsubscribeUrl()">Unsubscribe</Anchor></Text>
        </Container>
    </Body>
</Html>
