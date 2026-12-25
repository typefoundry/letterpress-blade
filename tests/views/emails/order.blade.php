{{-- The frame is <Layout>, which starts with <Html> --}}
<Layout>
    <Heading>Thank you, {{ $customer }}!</Heading>

    <Card title="Your order">
        @foreach ($items as [$name, $cents])
            <Row nostack>
                <Column><Text>{{ $name }}</Text></Column>
                <Column><Text><Price :cents="$cents" /></Text></Column>
            </Row>
        @endforeach
        <Hr />
        <Text class="total">Total <Price :cents="$email->total()" /></Text>
        <Slot name="footer">Delivery on Friday</Slot>
    </Card>

    <Button href="https://example.com/orders">Your orders</Button>

    <Slot name="footer"><Text>10 Main St, Berlin</Text></Slot>
</Layout>
